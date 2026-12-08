<?php

namespace App\Services;

use App\Models\AuditExport;
use App\Support\AttachmentStorage;
use App\Support\CsvSafe;
use Barryvdh\DomPDF\Facade\Pdf;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

/**
 * ============================================================================
 * Class AuditExportBuilder
 * ============================================================================
 * Deskripsi: Layanan pembangun berkas ekspor audit log (`CSV` streaming chunked
 *            dengan `CsvSafe`, atau `PDF` berbatas maksimal 2.000 baris) ke
 *            disk `AttachmentStorage`.
 *
 * ALUR KERJA (EXPORT BUILD FLOW):
 * 1. Bangun query terfilter via `AuditQuery` dan hitung jumlah baris kandidat.
 * 2. Tolak ekspor PDF jika melebihi `PDF_MAX_ROWS`.
 * 3. Render PDF (`exports.audit`) atau tulis CSV ber-BOM UTF-8 secara lazy chunked
 *    lalu unggah ke disk lampiran.
 * 4. Perbarui status `AuditExport` menjadi `ready` beserta `row_count` dan `path`.
 * ============================================================================
 */
class AuditExportBuilder
{
    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Batas baris maksimal untuk ekspor audit berformat PDF. */
    public const PDF_MAX_ROWS = 2000;

    /** Daftar header kolom berkas ekspor audit. */
    public const HEADINGS = ['Time (UTC)', 'Module', 'Event', 'Description', 'User', 'Email', 'Record', 'IP address', 'Browser', 'Changes'];

    /**
     * Inisialisasi pembangun ekspor dengan layanan query audit.
     *
     * @param  AuditQuery  $audit  Layanan penyusun query & presenter audit
     */
    public function __construct(private readonly AuditQuery $audit) {}

    // ============================================================================
    // 2. PEMBANGUNAN & PENGHAPUSAN BERKAS (BUILD & CLEANUP)
    // ============================================================================

    /**
     * Membangun berkas ekspor (CSV atau PDF), mengunggahnya ke disk, dan menandai `ready`.
     *
     * @param  AuditExport  $export  Model permintaan ekspor audit
     *
     * @throws RuntimeException Jika ekspor PDF melebihi batas baris `PDF_MAX_ROWS`
     */
    public function build(AuditExport $export): void
    {
        // [Tahap 1] Bangun query terfilter dan cek batas baris untuk format PDF
        $query = $this->audit->query(['scope' => $export->scope] + ($export->filters ?? []));
        $count = (clone $query)->count();

        if ($export->format === 'pdf' && $count > self::PDF_MAX_ROWS) {
            throw new RuntimeException('PDF exports are limited to '.self::PDF_MAX_ROWS." rows ($count match). Narrow the filters or export CSV.");
        }

        $path = "audit-exports/{$export->id}.{$export->format}";

        // [Tahap 2] Hasilkan berkas PDF atau CSV (dengan sanitasi CsvSafe) lalu simpan ke disk
        if ($export->format === 'pdf') {
            $rows = $query->limit(self::PDF_MAX_ROWS)->get()->map(fn (Activity $a) => $this->row($a))->all();
            $pdf = Pdf::loadView('exports.audit', ['rows' => $rows, 'headings' => self::HEADINGS, 'scope' => $export->scope, 'filters' => $export->filters, 'generatedAt' => now()->toDateTimeString()])->setPaper('a4', 'landscape');
            AttachmentStorage::disk()->put($path, $pdf->output());
        } else {
            $local = tempnam(sys_get_temp_dir(), 'audit');
            $out = fopen($local, 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::HEADINGS, ',', '"', '\\');
            $query->lazyById(500)->each(fn (Activity $a) => fputcsv($out, array_map([CsvSafe::class, 'cell'], $this->row($a)), ',', '"', '\\'));
            fclose($out);

            $stream = fopen($local, 'r');
            AttachmentStorage::disk()->put($path, $stream);
            fclose($stream);
            @unlink($local);
        }

        // [Tahap 3] Tandai permintaan ekspor telah siap diunduh
        $export->update(['status' => 'ready', 'row_count' => $count, 'path' => $path, 'error' => null]);
    }

    /**
     * Menghapus berkas fisik ekspor audit dari disk jika ada.
     *
     * @param  AuditExport  $export  Model ekspor target
     */
    public function delete(AuditExport $export): void
    {
        if ($export->path) {
            AttachmentStorage::disk()->delete($export->path);
        }
    }

    // ============================================================================
    // 3. HELPER PEMETAAN BARIS (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memetakan satu entri `Activity` menjadi array kolom terformat untuk ekspor.
     *
     * @param  Activity  $activity  Entri log aktivitas
     * @return list<string|int|null> Baris nilai kolom ekspor
     */
    private function row(Activity $activity): array
    {
        $item = $this->audit->present($activity);
        $changes = collect($item['changes'])->map(fn ($c) => $c['field'].': '.$this->show($c['old']).' → '.$this->show($c['new']))->implode('; ');

        return [
            $activity->created_at?->utc()->format('Y-m-d H:i:s'),
            $item['module'],
            $item['event'],
            $item['description'],
            $item['causer']['name'] ?? null,
            $item['causer']['email'] ?? null,
            $item['subject_type'] ? $item['subject_type'].' '.$item['subject_id'] : null,
            $item['ip_address'],
            $item['browser'],
            $changes,
        ];
    }

    /**
     * Memformat nilai perubahan field agar aman ditampilkan sebagai teks.
     *
     * @param  mixed  $value  Nilai lama/baru
     * @return string Representasi string nilai
     */
    private function show(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) ($value ?? '∅') : (string) json_encode($value);
    }
}
