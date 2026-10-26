<?php

namespace App\Providers;

use App\Services\PermissionRegistry;
use App\Support\Audit;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One instance per request/process: it memoises the permission matrix.
        $this->app->singleton(PermissionRegistry::class);
    }

    public function boot(): void
    {
        // One password rule for every place a password is chosen (own change, admin create/reset, import).
        Password::defaults(fn () => Password::min(10)->mixedCase()->numbers());

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('agency.api_rate_limit_per_minute', 60)))->by($request->user()?->id ?: $request->ip());
        });

        // Every audit row, including those the models' LogsActivity trait writes on its own, records the
        // caller's address and browser (see Audit::requestContext()).
        Activity::creating(function (Activity $activity) {
            [$ip, $agent] = Audit::requestContext();
            $activity->ip_address ??= $ip;
            $activity->user_agent ??= $agent;
        });

        // First-party SPA login uses the password grant (ecosystem pattern).
        Passport::enablePasswordGrant();

        Passport::tokensExpireIn(now()->addMinutes(config('services.passport.token_ttl_minutes')));
        Passport::refreshTokensExpireIn(now()->addDays(config('services.passport.refresh_ttl_days')));
        Passport::personalAccessTokensExpireIn(now()->addDays(config('services.passport.refresh_ttl_days')));
    }
}
