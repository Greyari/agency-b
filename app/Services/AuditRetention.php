<?php

namespace App\Services;

/**
 * ============================================================================
 * Class AuditRetention
 * ============================================================================
 * Deskripsi: Pengelola konfigurasi masa retensi (dalam hari) baris audit log di
 *            database sebelum diarsipkan oleh `audit:archive`. Nilai tersimpan di
 *            `app_settings` dan melakukan fallback ke `config/agency.php`.
 * ============================================================================
 */
class AuditRetention
{
    // ============================================================================
    // 1. KONSTANTA BATAS RETENSI & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Kunci penyimpanan pada `app_settings`. */
    public const SETTING = 'audit.retention';

    /** Batas minimal retensi aktivitas operasional (hari). */
    public const MIN_ACTIVITY_DAYS = 30;

    /** Batas minimal retensi log administrasi (hari). */
    public const MIN_ADMIN_DAYS = 90;

    /** Batas maksimal retensi (10 tahun dalam hari). */
    public const MAX_DAYS = 3650;

    /**
     * Inisialisasi layanan dengan store `AppSettings`.
     *
     * @param  AppSettings  $settings  Penyimpanan konfigurasi database
     */
    public function __construct(private readonly AppSettings $settings) {}

    // ============================================================================
    // 2. BACA & SIMPAN KEBIJAKAN RETENSI (PUBLIC API)
    // ============================================================================

    /**
     * Mengambil jumlah hari retensi aktif (`activity_days` dan `admin_days`).
     *
     * @return array{activity_days: int, admin_days: int} Pasangan hari retensi aktif
     */
    public function get(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);

        return [
            'activity_days' => (int) ($saved['activity_days'] ?? config('agency.audit.retention_days')),
            'admin_days' => (int) ($saved['admin_days'] ?? config('agency.audit.admin_retention_days')),
        ];
    }

    /**
     * Memperbarui masa retensi audit log pada `app_settings`.
     *
     * @param  int  $activityDays  Retensi log aktivitas (hari)
     * @param  int  $adminDays  Retensi log admin (hari)
     * @param  string|null  $by  Identitas pengubah
     */
    public function set(int $activityDays, int $adminDays, ?string $by): void
    {
        $this->settings->put(self::SETTING, ['activity_days' => $activityDays, 'admin_days' => $adminDays], $by);
    }

    /**
     * Mengembalikan nilai default retensi dari berkas `config/agency.php`.
     *
     * @return array{activity_days: int, admin_days: int} Pasangan hari retensi bawaan
     */
    public function defaults(): array
    {
        return ['activity_days' => (int) config('agency.audit.retention_days'), 'admin_days' => (int) config('agency.audit.admin_retention_days')];
    }
}
