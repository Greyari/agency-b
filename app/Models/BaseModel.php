<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Base for all Agency domain models — time-ordered UUID v7 string primary
 * keys (ecosystem convention; see D:\INIT-ASL\CLAUDE.md). Only `users.id`
 * stays bigint for Passport's oauth_* tables.
 */
abstract class BaseModel extends Model
{
    use HasUuids;

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }
}
