<?php

namespace App\Concerns;

use Illuminate\Http\Request;

/**
 * ============================================================================
 * Trait ParsesLookupParams
 * ============================================================================
 * Deskripsi: Trait utilitas parsing query-string bersama untuk endpoint daftar
 *            yang melayani dropdown pencarian dan tabel berhalaman.
 *
 * ALUR KERJA (PARAMETER PARSING FLOW):
 * 1. `perPage()`     : Membaca `perPage` / `per_page` secara aman dengan batas atas.
 * 2. `idList()`      : Mengurai `ids[]` atau `ids=a,b` untuk resolusi label item terpilih.
 * 3. `wantsPaging()` : Mendeteksi apakah pemanggil meminta format paginasi.
 * ============================================================================
 */
trait ParsesLookupParams
{
    /**
     * Mengambil ukuran halaman dari `perPage` atau `per_page` dengan validasi integer positif.
     * Nilai non-positif atau tidak valid dikembalikan ke `$default`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  int  $default  Ukuran halaman bawaan
     * @param  int  $max  Batas maksimum baris per halaman
     * @return int Jumlah item per halaman yang aman
     */
    protected function perPage(Request $request, int $default = 25, int $max = 100): int
    {
        $n = filter_var($request->input('perPage', $request->input('per_page')), FILTER_VALIDATE_INT);

        return ($n === false || $n < 1) ? $default : min($n, $max);
    }

    /**
     * Mengurai parameter `ids[]=a&ids[]=b` atau `ids=a,b` menjadi daftar ID tertrim,
     * atau `null` apabila parameter tidak dikirimkan.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return list<string>|null Daftar ID unik atau null jika tidak diminta
     */
    protected function idList(Request $request): ?array
    {
        if (! $request->has('ids')) {
            return null;
        }

        $raw = $request->input('ids');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $parts), fn ($v) => $v !== ''));
    }

    /**
     * Memeriksa apakah klien meminta respons berhalaman (`perPage`, `per_page`, atau `page`).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return bool True jika parameter paginasi disertakan
     */
    protected function wantsPaging(Request $request): bool
    {
        return $request->has('perPage') || $request->has('per_page') || $request->has('page');
    }
}
