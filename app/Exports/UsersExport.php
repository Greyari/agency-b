<?php

namespace App\Exports;

use App\Models\User;
use App\Support\CsvSafe;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * ============================================================================
 * Class UsersExport
 * ============================================================================
 * Deskripsi: Definisi ekspor daftar pengguna ke spreadsheet dengan kolom tetap
 *            dan secara eksplisit mengecualikan data kredensial/sensitif.
 *
 * ALUR KERJA (EXCEL EXPORT FLOW):
 * 1. `query()`    : Mengembalikan query builder terfilter dari controller.
 * 2. `headings()` : Menentukan header kolom tetap (`HEADINGS`).
 * 3. `map()`      : Memetakan baris `User` via `row()` dan membersihkannya dengan `CsvSafe::cell()`.
 * ============================================================================
 */
class UsersExport implements FromQuery, WithHeadings, WithMapping
{
    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Daftar judul kolom ekspor akun operator. */
    public const HEADINGS = ['Name', 'Email', 'Role', 'Status', 'Phone', 'Last login', 'Created'];

    /**
     * Inisialisasi ekspor dengan query builder terfilter.
     *
     * @param  Builder|EloquentBuilder|Relation  $query  Query daftar pengguna
     */
    public function __construct(private readonly mixed $query) {}

    // ============================================================================
    // 2. IMPLEMENTASI KONTRAK MAATWEBSITE EXCEL (EXPORT HOOKS)
    // ============================================================================

    /**
     * Mengembalikan query sumber data untuk diproses secara chunked oleh Maatwebsite Excel.
     *
     * @return Builder|EloquentBuilder|Relation Query builder pengguna
     */
    public function query(): Builder|EloquentBuilder|Relation
    {
        return $this->query;
    }

    /**
     * Mengembalikan daftar judul kolom spreadsheet.
     *
     * @return list<string> Header kolom ekspor
     */
    public function headings(): array
    {
        return self::HEADINGS;
    }

    /**
     * Memetakan satu model `User` menjadi baris sel yang aman dari formula injection.
     *
     * @param  mixed  $row  Model `User`
     * @return list<string|null> Baris sel spreadsheet
     */
    public function map(mixed $row): array
    {
        return array_map([CsvSafe::class, 'cell'], self::row($row));
    }

    // ============================================================================
    // 3. HELPER PEMETAAN BARIS (STATIC HELPERS)
    // ============================================================================

    /**
     * Menyusun array nilai kolom mentah untuk satu akun pengguna.
     *
     * @param  User  $user  Model pengguna
     * @return list<string|null> Nilai kolom terurut tanpa kolom kredensial
     */
    public static function row(User $user): array
    {
        return [
            $user->name,
            $user->email,
            $user->role,
            $user->is_active ? 'Active' : 'Inactive',
            $user->phone,
            $user->last_login_at?->format('Y-m-d H:i'),
            $user->created_at?->format('Y-m-d H:i'),
        ];
    }
}
