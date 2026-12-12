<?php

namespace App\Providers;

use App\Models\ApiKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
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
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');
            $emailKey = is_string($email) ? $email : '';

            return [
                Limit::perMinute(5)->by('email:'.$emailKey.'|'.$request->ip()),
                Limit::perMinute(20)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('api-key', function (Request $request): array {
            $apiKey = $request->attributes->get('api_key');

            if (! $apiKey instanceof ApiKey) {
                throw new LogicException('The api-key rate limiter requires the api_key request attribute.');
            }

            $user = $apiKey->user;
            $planValue = $user->plan->value;
            $planConfig = config("geo.plans.{$planValue}");

            if (! is_array($planConfig) || ! isset($planConfig['per_minute'], $planConfig['per_day'])) {
                throw new LogicException("Rate limits are not configured for the [{$planValue}] plan.");
            }

            $minuteKey = 'api-key:user:'.$user->getKey().':minute';
            $dayKey = 'api-key:user:'.$user->getKey().':day';

            return [
                Limit::perMinute((int) $planConfig['per_minute'])
                    ->by($minuteKey),
                Limit::perDay((int) $planConfig['per_day'])
                    ->by($dayKey),
            ];
        });

        RateLimiter::for('public', function (Request $request): Limit {
            return Limit::perMinute((int) config('geo.rate_limits.public_per_minute', 30))
                ->by('public:'.$request->ip());
        });

        RateLimiter::for('scraping', function (Request $request): Limit|Unlimited|array {
            $ip = 'ip:'.$request->ip();
            $limits = [];

            if ($request->filled('q')) {
                $limits[] = Limit::perMinute((int) config('geo.rate_limits.search_per_minute', 10))
                    ->by('search:'.$ip);
            }

            if ($request->filled('cursor')) {
                $limits[] = Limit::perDay((int) config('geo.rate_limits.cursor_pages_per_day', 50))
                    ->by('cursor:'.$ip);
            }

            return $limits === [] ? Limit::none() : $limits;
        });
    }
}
