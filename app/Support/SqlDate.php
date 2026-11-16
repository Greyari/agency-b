<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** The few date expressions the reports need, spelled for the driver in use: SQLite in the default test run, PostgreSQL everywhere else. */
final class SqlDate
{
    /** A date column as YYYY-MM. `$column` is a trusted literal, never input. */
    public static function yearMonth(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "STRFTIME('%Y-%m', {$column})"
            : "TO_CHAR({$column}, 'YYYY-MM')";
    }
}
