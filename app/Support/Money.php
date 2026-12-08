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
 * 5. `toWords()` : Mengonversi nominal mata uang (`USD`, `SGD`, `IDR`) menjadi teks terbilang.
 * ============================================================================
 */
final class Money
{
    // ============================================================================
    // 1. KONSTANTA TERBILANG & KONVERSI MONETER (CONSTANTS & FORMATTING)
    // ============================================================================

    /** Kata dasar angka 0–19 untuk konversi terbilang bahasa Inggris. */
    private const ONES = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
        'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
    ];

    /** Kata puluhan 20–90 untuk konversi terbilang bahasa Inggris. */
    private const TENS = [
        2 => 'twenty', 3 => 'thirty', 4 => 'forty', 5 => 'fifty',
        6 => 'sixty', 7 => 'seventy', 8 => 'eighty', 9 => 'ninety',
    ];

    /** Skala ribuan hingga kuadriliun. */
    private const SCALES = ['', 'thousand', 'million', 'billion', 'trillion', 'quadrillion'];

    /** Peta label satuan mata uang utama & desimal sesuai format dokumen PT. AST. */
    private const CURRENCY_UNITS = [
        'USD' => ['dollar', 'cent', 'cents', true],
        'SGD' => ['dollar', 'cent', 'cents', true],
        'IDR' => ['rupiah', 'sen', 'sen', false],
    ];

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

    // ============================================================================
    // 3. KONVERSI TERBILANG MATA UANG (AMOUNT IN WORDS)
    // ============================================================================

    /**
     * Mengonversi nominal uang menjadi kalimat terbilang resmi bergaya invoice PT. AST,
     * misalnya `"USD : Fifteen thousand three hundred fifty four dollar and five cents only"`
     * atau `"IDR : Two hundred ninety million six hundred forty thousand two hundred twenty rupiah"`.
     *
     * @param  BigDecimal|string|int|float  $amount  Nominal uang
     * @param  string  $currency  Kode mata uang (`USD`, `SGD`, `IDR`)
     * @return string Kalimat terbilang diawali kode mata uang
     */
    public static function toWords(BigDecimal|string|int|float $amount, string $currency): string
    {
        // [Tahap 1] Normalisasi nominal menjadi skala 2 HalfUp tanpa float dan pisahkan bagian bulat/desimal
        $code = strtoupper(trim($currency));
        $decimal = $amount instanceof BigDecimal ? $amount->toScale(2, RoundingMode::HalfUp) : self::of($amount);
        $negative = $decimal->isNegative();
        $text = self::format($negative ? $decimal->abs() : $decimal);
        [$wholeStr, $centsStr] = explode('.', $text);

        // [Tahap 2] Ubah angka bulat & sen ke kata bahasa Inggris (mengelompokkan tiap 3 digit)
        $wholeWords = self::integerToWords($wholeStr);
        $cents = (int) $centsStr;
        [$majorUnit, $minorSingular, $minorPlural, $alwaysOnly] = self::CURRENCY_UNITS[$code] ?? [strtolower($code), 'cent', 'cents', true];

        $parts = [];
        if ($negative && ($wholeStr !== '0' || $cents > 0)) {
            $parts[] = 'minus';
        }
        $parts[] = $wholeWords;
        $parts[] = $majorUnit;

        if ($cents > 0) {
            $parts[] = 'and';
            $parts[] = self::belowThousandToWords($cents);
            $parts[] = $cents === 1 ? $minorSingular : $minorPlural;
            $parts[] = 'only';
        } elseif ($alwaysOnly) {
            $parts[] = 'only';
        }

        return "{$code} : ".ucfirst(implode(' ', $parts));
    }

    /**
     * Mengonversi string bilangan bulat non-negatif menjadi kata bahasa Inggris.
     */
    private static function integerToWords(string $digits): string
    {
        $trimmed = ltrim($digits, '0');

        if ($trimmed === '') {
            return 'zero';
        }

        // Pecah digit dari kanan ke kiri (indeks 0 = satuan, 1 = ribu, 2 = juta, dst.) agar aman lintas arsitektur
        $chunks = array_map('strrev', str_split(strrev($trimmed), 3));
        $words = [];

        foreach ($chunks as $index => $chunk) {
            $value = (int) $chunk;

            if ($value === 0) {
                continue;
            }

            $chunkWord = self::belowThousandToWords($value);
            $scale = self::SCALES[$index] ?? '';
            $words[] = $scale === '' ? $chunkWord : "{$chunkWord} {$scale}";
        }

        return implode(' ', array_reverse($words));
    }

    /**
     * Mengonversi bilangan 1–999 (atau 0) menjadi kata bahasa Inggris tanpa tanda hubung.
     */
    private static function belowThousandToWords(int $number): string
    {
        if ($number < 20) {
            return self::ONES[$number];
        }

        if ($number < 100) {
            $ten = self::TENS[intdiv($number, 10)];
            $rem = $number % 10;

            return $rem === 0 ? $ten : "{$ten} ".self::ONES[$rem];
        }

        $hundred = self::ONES[intdiv($number, 100)].' hundred';
        $rem = $number % 100;

        return $rem === 0 ? $hundred : "{$hundred} ".self::belowThousandToWords($rem);
    }
}
