<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class PermissionRegistry
 * ============================================================================
 * Deskripsi: Pusat evaluasi & pengelolaan matrix kapabilitas RBAC. Nilai default
 *            diambil dari `config/permissions.php`, sedangkan override admin
 *            disimpan di `app_settings` (`role_permissions`) dan di-cache selamanya
 *            dengan cache-key berbasis hash definisi `config('permissions.capabilities')`.
 *
 * ALUR KERJA (PERMISSION MATRIX FLOW):
 * 1. `allows()` / `forRole()` : Evaluasi izin cepat (memoized in-memory + cache).
 * 2. `describe()` : Menyusun payload matrix lengkap untuk layar Roles.
 * 3. `update()`   : Memvalidasi guard rail (`Admin` selalu punya semua izin,
 *                   kapabilitas `locked` tidak boleh didelegasikan), menyimpan,
 *                   mengembalikan diff untuk audit, dan mem-flush cache.
 * ============================================================================
 */
class PermissionRegistry
{
    // ============================================================================
    // 1. KONSTANTA, MEMO & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Kunci penyimpanan matrix pada tabel `app_settings`. */
    public const SETTING = 'role_permissions';

    /** Prefiks kunci cache matrix izin. */
    private const CACHE_KEY = 'agency.permissions.matrix';

    /** @var array<string, list<string>>|null */
    private ?array $memo = null;

    /**
     * Inisialisasi registry izin dengan store pengaturan aplikasi.
     *
     * @param  AppSettings  $settings  Penyimpanan pengaturan aplikasi
     */
    public function __construct(private readonly AppSettings $settings) {}

    // ============================================================================
    // 2. EVALUASI IZIN & PEMBACAAN MATRIX (READ & AUTHORIZATION)
    // ============================================================================

    /**
     * Memeriksa apakah `$role` memegang `$capability`. Kapabilitas tak dikenal
     * selalu ditolak bagi siapa pun.
     *
     * @param  string|null  $role  Nama role pengguna
     * @param  string  $capability  Kunci kapabilitas
     * @return bool True jika diizinkan
     */
    public function allows(?string $role, string $capability): bool
    {
        if ($role === null) {
            return false;
        }

        if ($role === 'Admin') {
            return array_key_exists($capability, config('permissions.capabilities'));
        }

        return in_array($role, $this->matrix()[$capability] ?? [], true);
    }

    /**
     * Mengembalikan seluruh kunci kapabilitas yang dimiliki suatu role.
     *
     * @param  string|null  $role  Nama role pengguna
     * @return list<string> Daftar kapabilitas yang diizinkan
     */
    public function forRole(?string $role): array
    {
        return collect(array_keys(config('permissions.capabilities')))
            ->filter(fn (string $capability) => $this->allows($role, $capability))
            ->values()
            ->all();
    }

    /**
     * Mengembalikan matrix izin efektif (`capability => list<role>`, selalu menyertakan `Admin`).
     *
     * @return array<string, list<string>> Matrix izin aktif
     */
    public function matrix(): array
    {
        return $this->memo ??= Cache::rememberForever($this->cacheKey(), fn () => $this->build());
    }

    /**
     * Menyusun metadata lengkap untuk layar manajemen Roles di SPA.
     *
     * @return array{roles: list<string>, capabilities: list<array<string, mixed>>}
     */
    public function describe(): array
    {
        $matrix = $this->matrix();

        return [
            'roles' => config('permissions.roles'),
            'capabilities' => collect(config('permissions.capabilities'))->map(fn (array $def, string $key) => [
                'key' => $key,
                'group' => $def['group'],
                'label' => $def['label'],
                'locked' => (bool) ($def['locked'] ?? false),
                'roles' => $matrix[$key],
            ])->values()->all(),
        ];
    }

    // ============================================================================
    // 3. PEMBARUAN MATRIX & MANAJEMEN CACHE (MUTATION & CACHE)
    // ============================================================================

    /**
     * Memvalidasi dan menyimpan matrix izin baru, sekaligus menegakkan guard rail
     * agar tidak ada pemanggil yang dapat membypass aturan keamanan.
     *
     * @param  array<string, mixed>  $submitted  Peta `capability => list<role>`
     * @param  string|null  $by  Identitas pengubah
     * @return array<string, array{added: list<string>, removed: list<string>}> Diff perubahan untuk audit trail
     *
     * @throws ValidationException Jika role/kapabilitas tidak valid atau melanggar kunci admin
     */
    public function update(array $submitted, ?string $by): array
    {
        // [Tahap 1] Validasi seluruh kapabilitas, daftar role valid, dan aturan locked Admin-only
        $capabilities = config('permissions.capabilities');
        $validRoles = config('permissions.roles');
        $errors = [];
        $next = [];

        foreach ($capabilities as $key => $def) {
            $roles = $submitted[$key] ?? null;

            if (! is_array($roles) || array_diff($roles, $validRoles) !== []) {
                $errors["permissions.$key"] = ["Capability $key needs a list of valid roles."];

                continue;
            }

            $roles = array_values(array_unique(['Admin', ...$roles]));

            if (($def['locked'] ?? false) && array_diff($roles, ['Admin']) !== []) {
                $errors["permissions.$key"] = ["$key is administrator-only and cannot be granted to another role."];

                continue;
            }

            $next[$key] = $roles;
        }

        if (array_diff(array_keys($submitted), array_keys($capabilities)) !== []) {
            $errors['permissions'] = ['Unknown capability in the matrix.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // [Tahap 2] Hitung selisih penambahan/pencabutan role per kapabilitas untuk log audit
        $before = $this->matrix();
        $changes = [];

        foreach ($next as $key => $roles) {
            $added = array_values(array_diff($roles, $before[$key]));
            $removed = array_values(array_diff($before[$key], $roles));

            if ($added !== [] || $removed !== []) {
                $changes[$key] = ['added' => $added, 'removed' => $removed];
            }
        }

        // [Tahap 3] Simpan ke app_settings dan bersihkan memo/cache
        $this->settings->put(self::SETTING, $next, $by);
        $this->flush();

        return $changes;
    }

    /**
     * Menghapus memo in-memory dan cache persisten matrix izin.
     */
    public function flush(): void
    {
        $this->memo = null;
        Cache::forget($this->cacheKey());
    }

    // ============================================================================
    // 4. HELPER CACHE KEY & PENYUSUNAN MATRIX (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Menghasilkan cache key berdasar hash definisi `config/permissions.php` sehingga
     * deploy dengan kapabilitas baru otomatis membangun matrix segar tanpa flush manual.
     *
     * @return string Cache key unik versi definisi kapabilitas
     */
    private function cacheKey(): string
    {
        return self::CACHE_KEY.'.'.substr(sha1(json_encode(config('permissions.capabilities'), JSON_THROW_ON_ERROR)), 0, 12);
    }

    /**
     * Membangun matrix efektif dari konfigurasi bawaan ditambah override tersimpan.
     *
     * @return array<string, list<string>> Matrix kapabilitas -> role
     */
    private function build(): array
    {
        $saved = $this->settings->get(self::SETTING, []);
        $matrix = [];

        foreach (config('permissions.capabilities') as $key => $def) {
            $roles = ($def['locked'] ?? false) ? $def['roles'] : ($saved[$key] ?? $def['roles']);
            $matrix[$key] = array_values(array_unique(['Admin', ...$roles]));
        }

        return $matrix;
    }
}
