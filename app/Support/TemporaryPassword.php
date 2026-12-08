<?php

namespace App\Support;

/**
 * ============================================================================
 * Class TemporaryPassword
 * ============================================================================
 * Deskripsi: Generator password sementara sekali pakai (untuk reset massal,
 *            impor CSV, dan akun baru) yang selalu memenuhi kebijakan kompleksitas
 *            aplikasi serta menghindari karakter mirip (`0/O`, `1/l/I`).
 *
 * ALUR KERJA (PASSWORD GENERATION FLOW):
 * 1. Pastikan panjang minimal 10 karakter (bawaan 14).
 * 2. Sisipkan minimal satu huruf besar, satu huruf kecil, dan satu angka.
 * 3. Lengkapi sisa panjang secara acak kriptografis (`random_int`), lalu acak
 *    posisinya menggunakan Fisher-Yates shuffle.
 * ============================================================================
 */
final class TemporaryPassword
{
    // ============================================================================
    // 1. ALFABET AMAN TANPA KARAKTER AMBIGU (CONSTANTS)
    // ============================================================================

    /** Huruf kapital tanpa `I` dan `O`. */
    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** Huruf kecil tanpa `l`. */
    private const LOWER = 'abcdefghijkmnopqrstuvwxyz';

    /** Angka tanpa `0` dan `1`. */
    private const DIGITS = '23456789';

    // ============================================================================
    // 2. GENERATOR & HELPER ACAK (GENERATOR)
    // ============================================================================

    /**
     * Menghasilkan password sementara acak yang memenuhi kebijakan kekuatan password.
     *
     * @param  int  $length  Panjang target password (minimal dipaksa 10, bawaan 14)
     * @return string Password sementara yang aman dibaca manusia
     */
    public static function make(int $length = 14): string
    {
        // [Tahap 1] Jamin keberadaan minimal satu karakter dari tiap kelas wajib
        $length = max($length, 10);
        $all = self::UPPER.self::LOWER.self::DIGITS;

        // One of each class guaranteed, the rest uniform over everything, then shuffled so the classes are not at fixed positions.
        $chars = [self::pick(self::UPPER), self::pick(self::LOWER), self::pick(self::DIGITS)];

        // [Tahap 2] Lengkapi sisa panjang dari gabungan seluruh alfabet
        while (count($chars) < $length) {
            $chars[] = self::pick($all);
        }

        // [Tahap 3] Acak urutan karakter agar posisi kelas karakter tidak tetap
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Memilih satu karakter secara acak kriptografis dari string alfabet.
     *
     * @param  string  $alphabet  Kumpulan karakter kandidat
     * @return string Satu karakter terpilih
     */
    private static function pick(string $alphabet): string
    {
        return $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
}
