<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * ============================================================================
 * Class Money
 * ============================================================================
 * Deskripsi: Utilitas aritmetika uang presisi desimal (skala 2, HalfUp) berbasis
 *            `Brick\Math\BigDecimal` untuk penagihan invoice. Tidak pernah memakai
 *            float, `round()`, maupun `bcmath` agar konsisten di PostgreSQL & SQLite.
 *
 * ALUR KERJA (MONEY PRECISION HELPERS):
 * 1. `of()`      : Mengonversi string/angka DB atau JSON menjadi `BigDecimal` skala 2.
 * 2. `format()`  : Memformat `BigDecimal` sebagai string desimal dua digit (`1234.50`).
 * 3. `display()` : Memformat angka ribuan dengan koma untuk dokumen PDF legal (`1,234.50`).
 * 4. `sum()`     : Menjumlahkan koleksi nilai moneter secara eksak.
 * ============================================================================
 */
final class Money
{
    // ============================================================================
    // 1. KONVERSI & FORMAT MONETER (CONVERSION & FORMATTING)
    // ============================================================================

    /**
     * Mengonversi nilai angka/string dari DB atau payload JSON ke `BigDecimal` skala 2 (HalfUp).
     * Kolom decimal kembali sebagai string di PostgreSQL dan int/float di SQLite.
     *
     * @param  mixed  $value  Nilai moneter mentah
     * @return BigDecimal Desimal presisi 2 angka di belakang koma
     */
    public static function of(mixed $value): BigDecimal
    {
        // (string) on a float obeys `precision` (14 digits); json_encode uses serialize_precision, which round-trips.
        $text = is_float($value) ? (string) json_encode($value) : (string) $value;

        return BigDecimal::of($text)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Memformat `BigDecimal` menjadi string desimal standar dua digit.
     *
     * @param  BigDecimal  $amount  Nilai uang
     * @return string String dua desimal (misal `"14000000.00"`)
     */
    public static function format(BigDecimal $amount): string
    {
        return (string) $amount->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Memformat angka dengan pemisah ribuan koma untuk dokumen resmi (`"1,234,567.50"`),
     * selalu dua desimal HalfUp tanpa melalui aritmetika float.
     *
     * @param  BigDecimal|string  $amount  Nilai uang
     * @return string String terformat untuk tampilan PDF/UI
     */
    public static function display(BigDecimal|string $amount): string
    {
        $text = self::format($amount instanceof BigDecimal ? $amount : self::of($amount));
        [$whole, $cents] = explode('.', ltrim($text, '-'));
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));

        return (str_starts_with($text, '-') ? '-' : '').$grouped.'.'.$cents;
    }

    // ============================================================================
    // 2. AGREGASI EKSAK (AGGREGATION)
    // ============================================================================

    /**
     * Menjumlahkan kumpulan nilai moneter secara eksak menggunakan `BigDecimal`.
     *
     * @param  iterable<mixed>  $values  Daftar nilai moneter
     * @return BigDecimal Total penjumlahan eksak
     */
    public static function sum(iterable $values): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ($values as $value) {
            $total = $total->plus(self::of($value));
        }

        return $total;
    }
}
