<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * B6 splits status moves off `invoices.manage` into `invoices.issue` and `invoices.revise`. The Roles screen saves the whole
 * matrix in app_settings.role_permissions, keyed by capability, and an unsaved capability takes its config default: without
 * this, a role an administrator regranted `invoices.manage` would silently lose issuing and revising. Same technique as
 * 2026_10_29_100003_rename_job_order_capabilities. `settings.billing` is new and starts at its default.
 */
return new class extends Migration
{
    private const SPLIT = ['invoices.issue', 'invoices.revise'];

    public function up(): void
    {
        $saved = $this->saved();

        if (! is_array($saved) || ! array_key_exists('invoices.manage', $saved)) {
            return;
        }

        $next = $saved;

        foreach (self::SPLIT as $key) {
            $next[$key] ??= $saved['invoices.manage'];
        }

        $this->store($saved, $next);
    }

    public function down(): void
    {
        $saved = $this->saved();

        if (is_array($saved)) {
            $this->store($saved, array_diff_key($saved, array_flip(self::SPLIT)));
        }
    }

    private function saved(): mixed
    {
        $value = DB::table('app_settings')->where('key', 'role_permissions')->value('value');

        return is_string($value) ? json_decode($value, true) : null;
    }

    /**
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $next
     */
    private function store(array $saved, array $next): void
    {
        if ($next !== $saved) {
            DB::table('app_settings')->where('key', 'role_permissions')->update(['value' => json_encode($next), 'updated_at' => now()]);
        }
    }
};
