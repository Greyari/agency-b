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
 * The user list as a workbook. Columns are fixed and deliberately exclude everything credential-like: the export
 * is something an administrator emails around.
 */
class UsersExport implements FromQuery, WithHeadings, WithMapping
{
    public const HEADINGS = ['Name', 'Email', 'Role', 'Status', 'Phone', 'Last login', 'Created'];

    /** @param  Builder|EloquentBuilder|Relation  $query */
    public function __construct(private readonly mixed $query) {}

    public function query(): Builder|EloquentBuilder|Relation
    {
        return $this->query;
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }

    public function map(mixed $row): array
    {
        return array_map([CsvSafe::class, 'cell'], self::row($row));
    }

    /** @return list<string|null> */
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
