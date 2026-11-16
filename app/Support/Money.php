<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Amounts of money in the invoice code: exact decimals, two places, rounded HalfUp. Never a float, never round(), never
 * bcmath (it is not enabled everywhere this runs).
 */
final class Money
{
    /** A decimal column reads back as a string on PostgreSQL and as an int or float on SQLite; a JSON number arrives as a float. */
    public static function of(mixed $value): BigDecimal
    {
        // (string) on a float obeys `precision` (14 digits); json_encode uses serialize_precision, which round-trips.
        $text = is_float($value) ? (string) json_encode($value) : (string) $value;

        return BigDecimal::of($text)->toScale(2, RoundingMode::HalfUp);
    }

    public static function format(BigDecimal $amount): string
    {
        return (string) $amount->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * 1234567.5 becomes "1,234,567.50": thousands grouped, always two decimals, HalfUp, and never through a float. For a legal
     * document, where "14000000" would be wrong and "14,000,000.00" is right.
     */
    public static function display(BigDecimal|string $amount): string
    {
        $text = self::format($amount instanceof BigDecimal ? $amount : self::of($amount));
        [$whole, $cents] = explode('.', ltrim($text, '-'));
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));

        return (str_starts_with($text, '-') ? '-' : '').$grouped.'.'.$cents;
    }

    /** @param iterable<mixed> $values */
    public static function sum(iterable $values): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ($values as $value) {
            $total = $total->plus(self::of($value));
        }

        return $total;
    }
}
