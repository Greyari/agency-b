<?php

namespace App\Jobs;

use App\Models\AuditExport;
use App\Services\AuditExportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Builds one audit export file. Small exports run inline (dispatchSync), big ones on the queue worker; either way
 * the AuditExport row says queued → ready | failed, which the SPA polls.
 */
class BuildAuditExport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public function __construct(public readonly string $exportId) {}

    public function handle(AuditExportBuilder $builder): void
    {
        $export = AuditExport::find($this->exportId);

        if ($export === null) {
            return;
        }

        try {
            $builder->build($export);
        } catch (Throwable $e) {
            // The reason is shown to the person who asked for the export, so keep it to the message.
            $export->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }
    }

    public function failed(Throwable $e): void
    {
        AuditExport::whereKey($this->exportId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
    }
}
