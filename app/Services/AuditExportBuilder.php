<?php

namespace App\Services;

use App\Models\AuditExport;
use App\Support\AttachmentStorage;
use App\Support\CsvSafe;
use Barryvdh\DomPDF\Facade\Pdf;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

/** Writes the file for one AuditExport (CSV streamed in chunks, PDF capped) to the attachments disk. */
class AuditExportBuilder
{
    public const PDF_MAX_ROWS = 2000;

    public const HEADINGS = ['Time (UTC)', 'Module', 'Event', 'Description', 'User', 'Email', 'Record', 'IP address', 'Browser', 'Changes'];

    public function __construct(private readonly AuditQuery $audit) {}

    public function build(AuditExport $export): void
    {
        $query = $this->audit->query(['scope' => $export->scope] + ($export->filters ?? []));
        $count = (clone $query)->count();

        if ($export->format === 'pdf' && $count > self::PDF_MAX_ROWS) {
            throw new RuntimeException('PDF exports are limited to '.self::PDF_MAX_ROWS." rows ($count match). Narrow the filters or export CSV.");
        }

        $path = "audit-exports/{$export->id}.{$export->format}";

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

        $export->update(['status' => 'ready', 'row_count' => $count, 'path' => $path, 'error' => null]);
    }

    public function delete(AuditExport $export): void
    {
        if ($export->path) {
            AttachmentStorage::disk()->delete($export->path);
        }
    }

    /** @return list<string|int|null> */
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

    private function show(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) ($value ?? '∅') : (string) json_encode($value);
    }
}
