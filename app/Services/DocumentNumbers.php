<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Yearly document counters (`document_counters`): one row per (scope, year), e.g. ('job_order', 2026).
 *
 * The next number is ONE atomic statement, an upsert with RETURNING, never MAX(number)+1: two app instances
 * writing in the same second would read the same MAX and issue the same number. The upsert also makes the
 * first number of a year race-safe (the loser waits on the primary key, then increments), and its row lock
 * lasts until the CALLER's transaction ends: a caller that rolls back gives its number back, a second writer
 * waits. Same pattern as SRP's ReportNumberService (2026-09-22). The same SQL runs on PostgreSQL and on SQLite
 * 3.35+ (the test suite); only PostgreSQL can prove the locking: tests/Integration/DocumentNumbersConcurrencyTest.
 */
final class DocumentNumbers
{
    /** The business year follows Batam. The app stores UTC, and 1 Jan 06:00 WIB is still 31 Dec in UTC. */
    public const TIMEZONE = 'Asia/Jakarta';

    public const JOB_ORDER = 'job_order';

    public const INVOICE = 'invoice';

    public function next(string $scope, int $year): int
    {
        $now = now()->toDateTimeString();

        $row = DB::connection()->selectFromWriteConnection(
            'INSERT INTO document_counters (scope, year, last, created_at, updated_at) VALUES (?, ?, 1, ?, ?) '
            .'ON CONFLICT (scope, year) DO UPDATE SET last = document_counters.last + 1, updated_at = excluded.updated_at '
            .'RETURNING last',
            [$scope, $year, $now, $now],
        );

        return (int) $row[0]->last;
    }

    /** The year a document belongs to, in business time, whatever zone the instant was given in. */
    public static function yearOf(CarbonInterface $at): int
    {
        return (int) $at->copy()->setTimezone(self::TIMEZONE)->format('Y');
    }
}
