<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Services\ApiKeyGenerator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class AuthenticateApiKey
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query->has('api_key')) {
            throw new BadRequestHttpException('Send your key in the Authorization header.');
        }

        $bearerToken = $request->bearerToken();

        if ($bearerToken === null || $bearerToken === '') {
            throw new UnauthorizedHttpException('Bearer realm="geo-api"', 'Missing API key. Send it as Authorization: Bearer <key>.');
        }

        $keyPattern = sprintf('/\Ageo_(?:live|test)_[A-Za-z0-9]{%d}\z/', ApiKeyGenerator::SECRET_LENGTH);

        if (preg_match($keyPattern, $bearerToken) !== 1) {
            throw new UnauthorizedHttpException(
                'Bearer realm="geo-api"',
                "This doesn't look like a Geo API key. Check that you copied all of it.",
            );
        }

        $apiKey = ApiKey::query()
            ->where('hash', hash('sha256', $bearerToken))
            ->first();

        if ($apiKey === null) {
            throw new UnauthorizedHttpException(
                'Bearer realm="geo-api"',
                'Unknown API key. Check that you copied the correct key.',
            );
        }

        if ($apiKey->revoked_at !== null) {
            throw new UnauthorizedHttpException(
                'Bearer realm="geo-api"',
                'This API key has been revoked. Ask an administrator for a replacement.',
            );
        }

        if (! $apiKey->isUsable()) {
            throw new UnauthorizedHttpException(
                'Bearer realm="geo-api"',
                'This API key has expired. Create a new key.',
            );
        }

        $request->attributes->set('api_key', $apiKey);

        if ($apiKey->last_used_at === null || $apiKey->last_used_at->lt(now()->subMinute())) {
            $apiKey->last_used_at = now();
            $apiKey->save();
        }

        return $next($request);
    }
}
