<?php

namespace App\Http\Middleware;

use App\Exceptions\RateLimitExceededException;
use App\Models\ApiKey;
use App\Services\ApiKeyGenerator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class AuthenticateApiKey
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $failureKey = $this->failureKey($request);
        $maxFailures = (int) config('geo.rate_limits.failed_keys_per_minute', 10);

        if (RateLimiter::tooManyAttempts($failureKey, $maxFailures)) {
            $retryAfter = RateLimiter::availableIn($failureKey);

            throw new RateLimitExceededException(
                'https://geo-api.example/problems/rate-limit/failed-api-key',
                'Too many failed API-key attempts. Check the key and wait before retrying.',
                [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $maxFailures,
                    'X-RateLimit-Remaining' => '0',
                    'X-RateLimit-Reset' => (string) (time() + $retryAfter),
                ],
            );
        }

        if ($request->query->has('api_key')) {
            throw new BadRequestHttpException('Send your key in the Authorization header.');
        }

        $bearerToken = $request->bearerToken();

        if ($bearerToken === null || $bearerToken === '') {
            $this->rejectUnauthorized($request, 'Missing API key. Send it as Authorization: Bearer <key>.');
        }

        $keyPattern = sprintf('/\Ageo_(?:live|test)_[A-Za-z0-9]{%d}\z/', ApiKeyGenerator::SECRET_LENGTH);

        if (preg_match($keyPattern, $bearerToken) !== 1) {
            $this->rejectUnauthorized($request, "This doesn't look like a Geo API key. Check that you copied all of it.");
        }

        $apiKey = ApiKey::query()
            ->with('user')
            ->where('hash', hash('sha256', $bearerToken))
            ->first();

        if ($apiKey === null) {
            $this->rejectUnauthorized($request, 'Unknown API key. Check that you copied the correct key.');
        }

        if ($apiKey->revoked_at !== null) {
            $this->rejectUnauthorized($request, 'This API key has been revoked. Ask an administrator for a replacement.');
        }

        if (! $apiKey->isUsable()) {
            $this->rejectUnauthorized($request, 'This API key has expired. Create a new key.');
        }

        if ($ability !== null) {
            $allowedAbilities = config('geo.api_key_abilities.allowed');

            if (! in_array($ability, $allowedAbilities, true)) {
                throw new LogicException("The API-key middleware references an unknown ability: {$ability}");
            }

            if (! $apiKey->hasAbility($ability)) {
                throw new AccessDeniedHttpException(
                    'This API key does not have the required ability.',
                    null,
                    0,
                    [
                        'WWW-Authenticate' => sprintf(
                            'Bearer realm="geo-api", error="insufficient_scope", scope="%s"',
                            $ability,
                        ),
                    ],
                );
            }
        }

        $request->attributes->set('api_key', $apiKey);

        if ($apiKey->last_used_at === null || $apiKey->last_used_at->lt(now()->subMinute())) {
            $apiKey->last_used_at = now();
            $apiKey->save();
        }

        return $next($request);
    }

    private function failureKey(Request $request): string
    {
        return 'api-key-failures:'.$request->ip();
    }

    private function rejectUnauthorized(Request $request, string $message): never
    {
        RateLimiter::hit($this->failureKey($request), 60);

        throw new UnauthorizedHttpException('Bearer realm="geo-api"', $message);
    }
}
