<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The small admin-editable key/value store (table app_settings, value is JSON). Reads hit the database each
 * call: settings are read on admin screens and by the nightly archive, never on a hot path. The permission
 * matrix, which IS read on every request, caches itself (see PermissionRegistry).
 */
class AppSettings
{
    public function get(string $key, mixed $default = null): mixed
    {
        $raw = DB::table('app_settings')->where('key', $key)->value('value');

        return $raw === null ? $default : json_decode($raw, true);
    }

    public function put(string $key, mixed $value, ?string $by = null): void
    {
        $now = now();

        DB::table('app_settings')->upsert(
            [['key' => $key, 'value' => json_encode($value), 'updated_by' => $by, 'created_at' => $now, 'updated_at' => $now]],
            ['key'],
            ['value', 'updated_by', 'updated_at'],
        );
    }

    public function forget(string $key): void
    {
        DB::table('app_settings')->where('key', $key)->delete();
    }
}
