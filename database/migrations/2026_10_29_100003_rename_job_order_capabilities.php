<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Roles screen saves the whole matrix in app_settings.role_permissions, keyed by capability. Renaming a
 * capability in config without renaming the saved key silently drops an administrator's regrant
 * (PermissionRegistry::build() falls back to the config default). Key order is kept; activity_log rows of
 * past `permissions.updated` events keep the old names (the audit trail is append-only).
 */
return new class extends Migration
{
    private const RENAMES = ['portcalls.manage' => 'joborders.manage', 'portcalls.delete' => 'joborders.delete'];

    public function up(): void
    {
        $this->rename(self::RENAMES);
    }

    public function down(): void
    {
        $this->rename(array_flip(self::RENAMES));
    }

    /** @param array<string, string> $map old key => new key */
    private function rename(array $map): void
    {
        $value = DB::table('app_settings')->where('key', 'role_permissions')->value('value');
        $saved = is_string($value) ? json_decode($value, true) : null;

        if (! is_array($saved)) {
            return;
        }

        $next = [];

        foreach ($saved as $key => $roles) {
            $newKey = $map[$key] ?? $key;

            // Both spellings saved (should not happen): the new one wins, the old entry is dropped.
            if ($newKey !== $key && array_key_exists($newKey, $saved)) {
                continue;
            }

            $next[$newKey] = $roles;
        }

        if ($next !== $saved) {
            DB::table('app_settings')->where('key', 'role_permissions')->update(['value' => json_encode($next), 'updated_at' => now()]);
        }
    }
};
