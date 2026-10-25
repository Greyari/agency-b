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
 * Moves audit rows older than the retention to a compressed archive file on the attachments disk, then deletes
 * them from the table. A row is deleted only after its file is confirmed to exist: a failed upload loses nothing.
 * Ordinary activity and the administration trail are kept for different periods (Roles / Audit screen setting).
 * Also drops finished audit exports after a week. Scheduled daily in routes/console.php.
 */
class ArchiveAuditLogs extends Command
{
    protected $signature = 'audit:archive {--dry-run : Report what would be archived, change nothing}';

    protected $description = 'Archive audit rows older than the retention to a file and remove them from the database';

    private const CHUNK = 2000;

    private const EXPORT_KEEP_DAYS = 7;

    public function handle(AuditRetention $retention, AuditExportBuilder $exports): int
    {
        $days = $retention->get();
        $dry = (bool) $this->option('dry-run');

        $this->archive('activity', now()->subDays($days['activity_days']), $dry);
        $this->archive('admin', now()->subDays($days['admin_days']), $dry);

        if (! $dry) {
            AuditExport::where('created_at', '<', now()->subDays(self::EXPORT_KEEP_DAYS))->each(function (AuditExport $export) use ($exports) {
                $exports->delete($export);
                $export->delete();
            });
        }

        return self::SUCCESS;
    }

    private function archive(string $scope, Carbon $cutoff, bool $dry): void
    {
        $query = Activity::query()
            ->when($scope === 'admin', fn ($q) => $q->where('log_name', Audit::ADMIN), fn ($q) => $q->where(fn ($q) => $q->whereNull('log_name')->orWhereNotIn('log_name', [Audit::ADMIN])))
            ->where('created_at', '<', $cutoff);

        $count = (clone $query)->count();
        $this->info("$scope: $count row(s) older than {$cutoff->toDateString()}".($dry ? ' (dry run)' : ''));

        if ($count === 0 || $dry) {
            return;
        }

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

        $stream = fopen($local, 'r');
        AttachmentStorage::disk()->put($path, $stream);
        fclose($stream);
        @unlink($local);

        if (! AttachmentStorage::disk()->exists($path)) {
            $this->error("Archive file $path was not written; nothing was deleted.");

            return;
        }

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            Activity::whereIn('id', $chunk)->delete();
        }

        Audit::record(Audit::ADMIN, 'audit.archived', "Archived $count $scope audit row(s)", null, ['scope' => $scope, 'rows' => $count, 'file' => $path, 'older_than' => $cutoff->toDateString()]);
        $this->info("$scope: archived to $path");
    }

    /** @param  list<mixed>  $fields */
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
