<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * ============================================================================
 * Class Audit
 * ============================================================================
 * Deskripsi: Pintu tunggal pencatatan jejak audit aplikasi ke tabel `activity_log`
 *            (`spatie/laravel-activitylog`) untuk kanal `auth`, `data`, `export`,
 *            dan `admin`.
 *
 * ALUR KERJA & JAMINAN KEAMANAN (AUDIT GUARANTEES):
 * 1. Setiap baris log otomatis dilengkapi IP & User-Agent via `requestContext()`
 *    (juga dipanggil pada hook `Activity::creating` di `AppServiceProvider`).
 * 2. Seluruh kunci properti yang menyerupai kredensial/rahasia disensor menjadi
 *    `'[redacted]'` secara rekursif oleh `sanitize()`.
 * ============================================================================
 */
final class Audit
{
    // ============================================================================
    // 1. KONSTANTA KANAL LOG & POLA RAHASIA (CONSTANTS)
    // ============================================================================

    /** Kanal log autentikasi, kegagalan login, sesi, dan password. */
    public const AUTH = 'auth';

    /** Kanal log perubahan data operasional & master. */
    public const DATA = 'data';

    /** Kanal log unduhan, ekspor, dan impor spreadsheet/PDF. */
    public const EXPORT = 'export';

    /** Kanal log administrasi pengguna, role, izin, dan retensi audit. */
    public const ADMIN = 'admin';

    /** Nama log yang dikelompokkan sebagai aktivitas biasa (terpisah dari jejak admin). */
    public const ACTIVITY_LOGS = ['auth', 'data', 'export', 'default'];

    /** Pola regex nama kunci properti sensitif yang wajib disensor. */
    private const SECRET_KEY = '/pass(word)?|secret|token|authorization|api[-_]?key|credential|cookie|otp/i';

    // ============================================================================
    // 2. PENCATATAN EVENT & KONTEKS REQUEST (RECORDING & CONTEXT)
    // ============================================================================

    /**
     * Mencatat satu event audit dengan properti yang telah disanitasi.
     *
     * @param  string  $log  Nama kanal log (`Audit::AUTH`, `DATA`, `EXPORT`, `ADMIN`)
     * @param  string  $event  Nama event singkat (contoh: `auth.login`)
     * @param  string  $description  Deskripsi terbaca manusia
     * @param  Model|null  $subject  Model Eloquent target operasi (opsional)
     * @param  array<string, mixed>  $properties  Metadata tambahan event
     * @param  Model|null  $causer  Pelaku operasi (opsional)
     * @return Activity|null Entri aktivitas yang tersimpan
     */
    public static function record(
        string $log,
        string $event,
        string $description,
        ?Model $subject = null,
        array $properties = [],
        ?Model $causer = null,
    ): ?Activity {
        $logger = activity($log)
            ->event($event)
            ->causedBy($causer)
            ->withProperties(self::sanitize($properties));

        if ($subject !== null) {
            $logger->performedOn($subject);
        }

        $activity = $logger->log($description);

        return $activity instanceof Activity ? $activity : null;
    }

    /**
     * Mengambil IP address dan User-Agent (maks 500 char) dari request HTTP aktif,
     * atau `[null, null]` saat berjalan di console/scheduler di luar unit test.
     *
     * @return array{0: ?string, 1: ?string} Pasangan `[ip_address, user_agent]`
     */
    public static function requestContext(): array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return [null, null];
        }

        $request = request();
        $agent = $request->userAgent();

        return [$request->ip(), $agent === null ? null : mb_substr($agent, 0, 500)];
    }

    // ============================================================================
    // 3. SANITASI PROPERI RAHASIA (SECRET REDACTION)
    // ============================================================================

    /**
     * Memeriksa apakah nama kunci tergolong rahasia berdasarkan pola `SECRET_KEY`.
     *
     * @param  string  $key  Nama kunci properti
     * @return bool True jika nilai kunci harus disensor
     */
    public static function isSecretKey(string $key): bool
    {
        return (bool) preg_match(self::SECRET_KEY, $key);
    }

    /**
     * Mengganti nilai setiap kunci rahasia secara rekursif dengan `'[redacted]'`.
     *
     * @param  array<array-key, mixed>  $data  Array properti mentah
     * @return array<array-key, mixed> Array properti aman untuk disimpan
     */
    public static function sanitize(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSecretKey($key)) {
                $clean[$key] = '[redacted]';

                continue;
            }

            $clean[$key] = is_array($value) ? self::sanitize($value) : $value;
        }

        return $clean;
    }
}
