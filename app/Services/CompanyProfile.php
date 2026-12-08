<?php

namespace App\Services;

/**
 * ============================================================================
 * Class CompanyProfile
 * ============================================================================
 * Deskripsi: Pengelola profil perusahaan yang dicetak pada invoice (`app_settings`).
 *            Saat invoice diterbitkan, salinan profil dibekukan ke dalam
 *            `invoices.issue_snapshot`.
 *
 * ALUR KERJA (PROFILE MANAGEMENT):
 * 1. `get()` : Mengembalikan seluruh field profil dengan fallback `null`.
 * 2. `put()` : Menggabungkan perubahan parsial, menghitung selisih field untuk
 *    kebutuhan audit log, lalu menyimpan hanya jika ada perubahan nyata.
 * ============================================================================
 */
final class CompanyProfile
{
    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Kunci pengaturan pada tabel `app_settings`. */
    public const SETTING = 'company_profile';

    /** Daftar field resmi profil perusahaan. */
    public const FIELDS = ['name', 'address', 'npwp', 'phone', 'email', 'tagline', 'fax', 'website'];

    /**
     * Inisialisasi layanan profil perusahaan.
     *
     * @param  AppSettings  $settings  Penyimpanan pengaturan aplikasi
     */
    public function __construct(private readonly AppSettings $settings) {}

    // ============================================================================
    // 2. BACA & PERBARUI PROFIL (PUBLIC API)
    // ============================================================================

    /**
     * Mengambil seluruh field profil perusahaan dengan nilai `null` bila belum diisi.
     *
     * @return array<string, string|null> Peta field profil perusahaan
     */
    public function get(): array
    {
        $saved = $this->settings->get(self::SETTING, []);

        return array_map(fn (string $field) => $saved[$field] ?? null, array_combine(self::FIELDS, self::FIELDS));
    }

    /**
     * Menggabungkan `$changes` ke profil tersimpan (field tidak disebut dipertahankan,
     * `null` mengosongkan, key asing diabaikan). Tidak menulis jika tidak ada perubahan.
     *
     * @param  array<string, mixed>  $changes  Field yang diperbarui
     * @param  string|null  $by  Identitas pengguna pengubah
     * @return array<string, array{old: ?string, new: ?string}> Pasangan perubahan untuk audit trail
     */
    public function put(array $changes, ?string $by): array
    {
        // [Tahap 1] Gabungkan perubahan hanya untuk field resmi yang diizinkan
        $before = $this->get();
        $after = array_merge($before, array_intersect_key($changes, array_flip(self::FIELDS)));
        $pairs = [];

        // [Tahap 2] Hitung selisih nilai lama vs baru untuk catatan audit
        foreach (self::FIELDS as $field) {
            if ($before[$field] !== $after[$field]) {
                $pairs[$field] = ['old' => $before[$field], 'new' => $after[$field]];
            }
        }

        // [Tahap 3] Simpan hanya jika ada minimal satu field yang berubah
        if ($pairs !== []) {
            $this->settings->put(self::SETTING, $after, $by);
        }

        return $pairs;
    }
}
