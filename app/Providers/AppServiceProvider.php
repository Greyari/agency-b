<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // First-party SPA login uses the password grant (ecosystem pattern).
        Passport::enablePasswordGrant();

        Passport::tokensExpireIn(now()->addMinutes(config('services.passport.token_ttl_minutes')));
        Passport::refreshTokensExpireIn(now()->addDays(config('services.passport.refresh_ttl_days')));
        Passport::personalAccessTokensExpireIn(now()->addDays(config('services.passport.refresh_ttl_days')));
    }
}
