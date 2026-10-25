<?php

namespace App\Support;

/**
 * Spreadsheet formula injection: a cell that starts with = + - @ (or a tab/CR) is evaluated by Excel and LibreOffice.
 * A user can choose their own name, so an export must not hand that back as a formula. The conventional defence is a
 * leading apostrophe, which spreadsheet programs treat as "text".
 */
final class CsvSafe
{
    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
