<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** B3: a port call is a Job Order down to the table, the foreign-key columns and the index names (both drivers). */
final class JobOrderSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_port_calls_is_now_job_orders_down_to_the_foreign_keys(): void
    {
        $this->assertTrue(Schema::hasTable('job_orders'));
        $this->assertFalse(Schema::hasTable('port_calls'));

        foreach (['follow_ups', 'invoices'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'job_order_id'), "$table.job_order_id");
            $this->assertFalse(Schema::hasColumn($table, 'port_call_id'), "$table.port_call_id");

            $fk = collect(Schema::getForeignKeys($table))->first(fn (array $f) => $f['columns'] === ['job_order_id']);
            $this->assertNotNull($fk, "$table.job_order_id has no foreign key");
            $this->assertSame('job_orders', $fk['foreign_table']);
        }
    }

    public function test_no_index_is_still_named_after_port_calls(): void
    {
        $names = collect(['job_orders', 'follow_ups', 'invoices'])
            ->flatMap(fn (string $table) => array_column(Schema::getIndexes($table), 'name'))
            ->all();

        $this->assertSame([], array_values(array_filter($names, fn (string $n) => str_contains($n, 'port_call'))));

        foreach (['job_orders_status_index', 'job_orders_eta_index', 'job_orders_owner_id_index', 'invoices_job_order_id_index', 'follow_ups_job_order_id_index'] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    /**
     * down() renames the indexes while the table is still job_orders. On SQLite getIndexes() also lists the primary
     * key (sqlite_autoindex_job_orders_1), which cannot be renamed: without the skip the rollback stopped half-way.
     */
    public function test_the_migration_rolls_back_and_forward(): void
    {
        $migration = require database_path('migrations/2026_10_29_100002_rename_port_calls_to_job_orders.php');

        $migration->down();
        $this->assertTrue(Schema::hasTable('port_calls'));
        $this->assertTrue(Schema::hasColumn('invoices', 'port_call_id'));
        $this->assertContains('invoices_port_call_id_index', array_column(Schema::getIndexes('invoices'), 'name'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('job_orders'));
        $this->assertContains('invoices_job_order_id_index', array_column(Schema::getIndexes('invoices'), 'name'));
    }
}
