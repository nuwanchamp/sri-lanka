<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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

        RateLimiter::for('api-key', function (Request $request): Limit {
            $apiKey = $request->attributes->get('api_key');

            return Limit::perMinute((int) config('geo.rate_limits.api_key_per_minute', 60))
                ->by('api-key:'.$apiKey->getKey());
        });

        RateLimiter::for('public', function (Request $request): Limit {
            return Limit::perMinute((int) config('geo.rate_limits.public_per_minute', 30))
                ->by('public:'.$request->ip());
        });
    }
}
