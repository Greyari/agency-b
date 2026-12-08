<?php

namespace App\Jobs;

use App\Models\AuditExport;
use App\Services\AuditExportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * ============================================================================
 * Class BuildAuditExport
 * ============================================================================
 * Deskripsi: Antrean job untuk menyusun berkas ekspor audit log. Ekspor berukuran
 *            kecil dijalankan sinkron (`dispatchSync`), sedangkan ukuran besar
 *            diproses worker antrean agar request HTTP tidak timeout.
 *
 * ALUR KERJA (BACKGROUND JOB FLOW):
 * 1. Cari baris `AuditExport` berdasarkan `$exportId`; hentikan jika tidak ditemukan.
 * 2. Delegasikan penyusunan file CSV/XLSX ke `AuditExportBuilder::build()`.
 * 3. Jika terjadi error, tandai status `failed` beserta ringkasan pesan error (maks 500
 *    karakter) untuk ditampilkan saat SPA melakukan polling.
 * ============================================================================
 */
class BuildAuditExport implements ShouldQueue
{
    use Queueable;

    // ============================================================================
    // 1. KONFIGURASI ANTREAN (QUEUE PROPERTIES)
    // ============================================================================

    /** Batas waktu eksekusi job dalam detik. */
    public int $timeout = 80;

    /** Jumlah percobaan maksimal agar ekspor gagal tidak diulang diam-diam. */
    public int $tries = 1;

    /**
     * Membuat instance job untuk ID permintaan ekspor audit tertentu.
     *
     * @param  string  $exportId  UUID baris `AuditExport`
     */
    public function __construct(public readonly string $exportId) {}

    // ============================================================================
    // 2. EKSEKUSI & PENANGANAN KEGAGALAN (JOB HANDLERS)
    // ============================================================================

    /**
     * Menjalankan penyusunan berkas ekspor audit.
     *
     * @param  AuditExportBuilder  $builder  Service pembangun berkas ekspor
     */
    public function handle(AuditExportBuilder $builder): void
    {
        // [Tahap 1] Muat catatan AuditExport target
        $export = AuditExport::find($this->exportId);

        if ($export === null) {
            return;
        }

        // [Tahap 2] Bangun file ekspor dan tangkap kegagalan secara aman
        try {
            $builder->build($export);
        } catch (Throwable $e) {
            // The reason is shown to the person who asked for the export, so keep it to the message.
            $export->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }
    }

    /**
     * Menandai status ekspor sebagai `failed` saat job gagal pada level worker.
     *
     * @param  Throwable  $e  Pengecualian penyebab kegagalan
     */
    public function failed(Throwable $e): void
    {
        AuditExport::whereKey($this->exportId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
    }
}
