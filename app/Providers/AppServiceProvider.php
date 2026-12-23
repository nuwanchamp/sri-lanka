<?php

namespace App\Providers;

use App\Exceptions\RateLimitExceededException;
use App\Models\ApiKey;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Feature;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Feature::define('district-stats', fn (): bool => (bool) config('features.district_stats', false));

        EnsureFeaturesAreActive::whenInactive(static function (): never {
            abort(404);
        });

        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');
            $emailKey = is_string($email) ? $email : '';

            return [
                Limit::perMinute(5)
                    ->by('email:'.$emailKey.'|'.$request->ip())
                    ->response($this->rateLimitResponse(
                        'https://geo-api.example/problems/rate-limit/login',
                        'Too many login attempts. Wait before trying again.',
                    )),
                Limit::perMinute(20)
                    ->by('ip:'.$request->ip())
                    ->response($this->rateLimitResponse(
                        'https://geo-api.example/problems/rate-limit/login',
                        'Too many login attempts. Wait before trying again.',
                    )),
            ];
        });

        RateLimiter::for('api-key', function (Request $request): array {
            $apiKey = $request->attributes->get('api_key');

            if (! $apiKey instanceof ApiKey) {
                throw new LogicException('The api-key rate limiter requires the api_key request attribute.');
            }

            $user = $apiKey->user;

            if ($user === null) {
                throw new LogicException('The api-key rate limiter requires the api_key request attribute to have a valid user.');
            }
            $planValue = $user->plan->value;
            $planConfig = config("geo.plans.{$planValue}");

            if (! is_array($planConfig) || ! isset($planConfig['per_minute'], $planConfig['per_day'])) {
                throw new LogicException("Rate limits are not configured for the [{$planValue}] plan.");
            }

            $minuteKey = 'api-key:user:'.$user->getKey().':minute';
            $dayKey = 'api-key:user:'.$user->getKey().':day';

            return [
                Limit::perMinute((int) $planConfig['per_minute'])
                    ->by($minuteKey)
                    ->response($this->rateLimitResponse(
                        'https://geo-api.example/problems/rate-limit/plan-quota',
                        'Your plan quota is exhausted. Wait for the quota window to reset.',
                    )),
                Limit::perDay((int) $planConfig['per_day'])
                    ->by($dayKey)
                    ->response($this->rateLimitResponse(
                        'https://geo-api.example/problems/rate-limit/plan-quota',
                        'Your plan quota is exhausted. Wait for the quota window to reset.',
                    )),
            ];
        });

        RateLimiter::for('public', function (Request $request): Limit {
            return Limit::perMinute((int) config('geo.rate_limits.public_per_minute', 30))
                ->by('public:'.$request->ip())
                ->response($this->rateLimitResponse(
                    'https://geo-api.example/problems/rate-limit/public',
                    'Too many requests. Wait before trying again.',
                ));
        });

        RateLimiter::for('scraping', function (Request $request): Limit|Unlimited|array {
            $ip = 'ip:'.$request->ip();
            $limits = [];

            if ($request->filled('q')) {
                $limits[] = Limit::perMinute((int) config('geo.rate_limits.search_per_minute', 10))
                    ->by('search:'.$ip)
                    ->response($this->rateLimitResponse(
                        'https://geo-api.example/problems/rate-limit/city-search',
                        'Too many city searches. Wait before searching again.',
                    ));
            }

            if ($request->filled('cursor')) {
                $limits[] = Limit::perDay((int) config('geo.rate_limits.cursor_pages_per_day', 50))
                    ->by('cursor:'.$ip)
                    ->response($this->rateLimitResponse(
                        'https://geo-api.example/problems/rate-limit/cursor-pages',
                        'Too many cursor pages requested. Retry after the interval in Retry-After.',
                    ));
            }

            return $limits === [] ? Limit::none() : $limits;
        });
    }

    private function rateLimitResponse(string $problemType, string $detail): Closure
    {
        return static function (Request $request, array $headers) use ($problemType, $detail): never {
            throw new RateLimitExceededException($problemType, $detail, $headers);
        };
    }
}
