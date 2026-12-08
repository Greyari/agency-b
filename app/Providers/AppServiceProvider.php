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

/**
 * ============================================================================
 * Class AppServiceProvider
 * ============================================================================
 * Deskripsi: Service provider utama aplikasi untuk registrasi singleton layanan,
 *            kebijakan password global, rate limiter API, konteks audit otomatis,
 *            dan konfigurasi token Laravel Passport.
 *
 * ALUR KERJA (BOOTSTRAPPING FLOW):
 * 1. `register()`: Mendaftarkan `PermissionRegistry` sebagai singleton per request/proses
 *    agar matrix izin hanya dimuat dan dimemoisasi satu kali.
 * 2. `boot()`:
 *    - Menetapkan aturan kekuatan password global (`Password::defaults()`).
 *    - Mengonfigurasi rate limiter `'api'` per pengguna terautentikasi atau IP.
 *    - Mengaitkan listener `Activity::creating` untuk menyisipkan `ip_address` dan
 *      `user_agent` secara otomatis ke setiap catatan audit log.
 *    - Mengaktifkan Passport password grant beserta masa berlaku token & refresh token.
 * ============================================================================
 */
class AppServiceProvider extends ServiceProvider
{
    // ============================================================================
    // 1. REGISTRASI LAYANAN (CONTAINER BINDINGS)
    // ============================================================================

    /**
     * Mendaftarkan binding dan singleton layanan aplikasi ke container.
     */
    public function register(): void
    {
        // One instance per request/process: it memoises the permission matrix.
        $this->app->singleton(PermissionRegistry::class);
    }

    // ============================================================================
    // 2. BOOTSTRAP KEBIJAKAN, AUDIT & PASSPORT (APPLICATION BOOT)
    // ============================================================================

    /**
     * Melakukan inisialisasi kebijakan global, rate limiter, hook audit, dan Passport.
     */
    public function boot(): void
    {
        // [Tahap 1] Tetapkan kebijakan kekuatan password terpusat untuk seluruh alur pembuatan/ubah password
        // One password rule for every place a password is chosen (own change, admin create/reset, import).
        Password::defaults(fn () => Password::min(10)->mixedCase()->numbers());

        // [Tahap 2] Konfigurasikan rate limiter API per pengguna (atau IP untuk anonim)
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('agency.api_rate_limit_per_minute', 60)))->by($request->user()?->id ?: $request->ip());
        });

        // [Tahap 3] Lengkapi konteks IP & User-Agent secara otomatis pada setiap entri Spatie Activity
        // Every audit row, including those the models' LogsActivity trait writes on its own, records the
        // caller's address and browser (see Audit::requestContext()).
        Activity::creating(function (Activity $activity) {
            [$ip, $agent] = Audit::requestContext();
            $activity->ip_address ??= $ip;
            $activity->user_agent ??= $agent;
        });

        // [Tahap 4] Aktifkan OAuth2 password grant dan masa berlaku token Laravel Passport
        // First-party SPA login uses the password grant (ecosystem pattern).
        Passport::enablePasswordGrant();

        Passport::tokensExpireIn(now()->addMinutes(config('services.passport.token_ttl_minutes')));
        Passport::refreshTokensExpireIn(now()->addDays(config('services.passport.refresh_ttl_days')));
        Passport::personalAccessTokensExpireIn(now()->addDays(config('services.passport.refresh_ttl_days')));
    }
}
