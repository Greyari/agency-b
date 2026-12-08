<?php

namespace App\Console\Commands;

use App\Models\AuditExport;
use App\Services\AuditExportBuilder;
use App\Services\AuditRetention;
use App\Support\AttachmentStorage;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * ============================================================================
 * Class ArchiveAuditLogs
 * ============================================================================
 * Deskripsi: Perintah Artisan (`audit:archive`) untuk memindahkan baris log audit
 *            yang melewati masa retensi ke berkas arsip terkompresi (`.csv.gz`)
 *            pada disk lampiran sebelum menghapusnya dari tabel `activity_log`.
 *            Juga membersihkan berkas `AuditExport` yang berumur lebih dari 7 hari.
 *
 * ALUR KERJA (RETENTION ARCHIVAL FLOW):
 * 1. Ambil konfigurasi jumlah hari retensi `activity_days` dan `admin_days`.
 * 2. Untuk masing-masing scope (`activity` dan `admin`), kueri baris lebih tua
 *    dari batas tanggal retensi dan tulis ke file `.csv.gz` sementara (dilewati bila `--dry-run`).
 * 3. Unggah arsip ke `AttachmentStorage::disk()` dan pastikan file benar-benar ada
 *    sebelum menghapus baris dari database secara chunked agar tidak ada data hilang.
 * 4. Catat event `audit.archived` ke log `Audit::ADMIN` dan bersihkan ekspor lama.
 * ============================================================================
 */
class ArchiveAuditLogs extends Command
{
    // ============================================================================
    // 1. KONFIGURASI SIGNATURE & KONSTANTA (SIGNATURE & CONSTANTS)
    // ============================================================================

    /** @var string */
    protected $signature = 'audit:archive {--dry-run : Report what would be archived, change nothing}';

    /** @var string */
    protected $description = 'Archive audit rows older than the retention to a file and remove them from the database';

    /** Ukuran batch pembacaan dan penghapusan baris audit. */
    private const CHUNK = 2000;

    /** Masa simpan berkas ekspor audit selesai sebelum dibersihkan otomatis. */
    private const EXPORT_KEEP_DAYS = 7;

    // ============================================================================
    // 2. EKSEKUSI PERINTAH (COMMAND HANDLER)
    // ============================================================================

    /**
     * Menjalankan pengarsipan log aktivitas dan log admin sesuai retensi aktif.
     *
     * @param  AuditRetention  $retention  Layanan pembaca kebijakan hari retensi
     * @param  AuditExportBuilder  $exports  Layanan pembersih berkas ekspor audit
     * @return int Kode keluar perintah Artisan (`SUCCESS`)
     */
    public function handle(AuditRetention $retention, AuditExportBuilder $exports): int
    {
        // [Tahap 1] Ambil batas retensi dan mode eksekusi (dry-run atau tulis nyata)
        $days = $retention->get();
        $dry = (bool) $this->option('dry-run');

        // [Tahap 2] Arsipkan log aktivitas umum dan log administrasi secara terpisah
        $this->archive('activity', now()->subDays($days['activity_days']), $dry);
        $this->archive('admin', now()->subDays($days['admin_days']), $dry);

        // [Tahap 3] Hapus berkas ekspor audit yang sudah berusia lebih dari 7 hari
        if (! $dry) {
            AuditExport::where('created_at', '<', now()->subDays(self::EXPORT_KEEP_DAYS))->each(function (AuditExport $export) use ($exports) {
                $exports->delete($export);
                $export->delete();
            });
        }

        return self::SUCCESS;
    }

    // ============================================================================
    // 3. HELPER PENGARSIPAN & FORMAT CSV (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengarsipkan seluruh baris audit untuk scope tertentu sebelum tanggal batas.
     *
     * @param  string  $scope  Lingkup log (`activity` atau `admin`)
     * @param  Carbon  $cutoff  Batas waktu terlama yang masih dipertahankan di DB
     * @param  bool  $dry  Jika true, hanya laporkan jumlah baris tanpa menulis/menghapus
     */
    private function archive(string $scope, Carbon $cutoff, bool $dry): void
    {
        // [Tahap 1] Bangun query sesuai scope retensi dan hitung jumlah baris kandidat
        $query = Activity::query()
            ->when($scope === 'admin', fn ($q) => $q->where('log_name', Audit::ADMIN), fn ($q) => $q->where(fn ($q) => $q->whereNull('log_name')->orWhereNotIn('log_name', [Audit::ADMIN])))
            ->where('created_at', '<', $cutoff);

        $count = (clone $query)->count();
        $this->info("$scope: $count row(s) older than {$cutoff->toDateString()}".($dry ? ' (dry run)' : ''));

        if ($count === 0 || $dry) {
            return;
        }

        // [Tahap 2] Tulis baris kandidat ke arsip CSV terkompresi gzip sementara
        $path = trim((string) config('agency.audit.archive_path'), '/').'/'.$scope.'-'.now()->format('Ymd-His').'.csv.gz';

        $local = tempnam(sys_get_temp_dir(), 'archive');
        $gz = gzopen($local, 'wb9');
        gzwrite($gz, implode(',', ['id', 'created_at', 'log_name', 'event', 'description', 'causer_id', 'subject_type', 'subject_id', 'ip_address', 'user_agent', 'properties', 'attribute_changes'])."\n");

        $ids = [];
        (clone $query)->orderBy('id')->chunkById(self::CHUNK, function ($rows) use ($gz, &$ids) {
            foreach ($rows as $row) {
                $ids[] = $row->id;
                gzwrite($gz, $this->csvLine([
                    $row->id, $row->created_at?->toIso8601String(), $row->log_name, $row->event, $row->description, $row->causer_id,
                    $row->subject_type, $row->subject_id, $row->ip_address, $row->user_agent,
                    json_encode(Audit::sanitize($row->properties?->toArray() ?? [])), json_encode($row->attribute_changes),
                ]));
            }
        });
        gzclose($gz);

        // [Tahap 3] Unggah ke disk lampiran dan verifikasi eksistensi berkas sebelum hapus DB
        $stream = fopen($local, 'r');
        AttachmentStorage::disk()->put($path, $stream);
        fclose($stream);
        @unlink($local);

        if (! AttachmentStorage::disk()->exists($path)) {
            $this->error("Archive file $path was not written; nothing was deleted.");

            return;
        }

        // [Tahap 4] Hapus baris yang telah terarsip secara chunked dan catat ke audit admin
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            Activity::whereIn('id', $chunk)->delete();
        }

        Audit::record(Audit::ADMIN, 'audit.archived', "Archived $count $scope audit row(s)", null, ['scope' => $scope, 'rows' => $count, 'file' => $path, 'older_than' => $cutoff->toDateString()]);
        $this->info("$scope: archived to $path");
    }

    /**
     * Memformat satu baris array menjadi baris CSV RFC-4180.
     *
     * @param  list<mixed>  $fields  Nilai kolom satu baris
     * @return string Baris CSV berakhiran newline
     */
    private function csvLine(array $fields): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $fields, ',', '"', '\\');
        rewind($out);
        $line = (string) stream_get_contents($out);
        fclose($out);

        return $line;
    }
}
