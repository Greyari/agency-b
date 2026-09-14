<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Self-contained clients directory (owner decision 2026-07-15): Agency no
 * longer needs Master Data at runtime. Clients live locally; master `owners`
 * (Master Data was retired 2026-09-10; Agency owns this table outright.)
 *
 * Backfill: port_calls.owner_id already holds master owner UUIDs — each
 * distinct id becomes a local client row that KEEPS that UUID as its primary
 * key, so every existing port_calls.owner_id reference stays valid untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->text('billing_address')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 50)->nullable();
            $table->uuid('master_owner_id')->nullable();  // link to master owners.id once synced
            $table->timestamp('synced_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->backfillFromPortCalls();

        // Case-insensitive unique name + one local row per master owner;
        // partial so soft-deleted clients free both. Created AFTER the
        // backfill, which de-duplicates names itself.
        DB::statement(
            'CREATE UNIQUE INDEX clients_name_unique'
            .' ON clients (LOWER(name)) WHERE deleted_at IS NULL'
        );
        DB::statement(
            'CREATE UNIQUE INDEX clients_master_owner_unique'
            .' ON clients (master_owner_id)'
            .' WHERE master_owner_id IS NOT NULL AND deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }

    private function backfillFromPortCalls(): void
    {
        // Last-write-wins snapshot per owner id (includes soft-deleted calls,
        // so no reference is left dangling).
        $calls = DB::table('port_calls')
            ->select('owner_id', 'owner_name', 'updated_at')
            ->whereNotNull('owner_id')
            ->orderBy('updated_at')
            ->get();

        $names = [];
        foreach ($calls as $call) {
            $names[$call->owner_id] = $call->owner_name;
        }

        $used = [];
        $now = now();

        foreach ($names as $ownerId => $ownerName) {
            $name = trim((string) $ownerName) !== ''
                ? trim($ownerName)
                : 'Unknown client '.substr($ownerId, 0, 8);

            // Two master owners may share a name snapshot (pre-merge
            // duplicates); disambiguate so the unique index can be built.
            if (isset($used[mb_strtolower($name)])) {
                $name .= ' ('.substr($ownerId, 0, 8).')';
            }
            $used[mb_strtolower($name)] = true;

            DB::table('clients')->insert([
                'id' => $ownerId,
                'name' => $name,
                'master_owner_id' => $ownerId,
                'synced_at' => $now,
                'is_active' => true,
                'created_by' => 'backfill:port_calls',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
