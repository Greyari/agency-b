<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B3: a port call is a Job Order, down to the table name. Renaming a table or a column does not rename the
 * indexes and constraints PostgreSQL named after it (port_calls_pkey, invoices_port_call_id_foreign, …). Left
 * alone, a later dropForeign(['job_order_id']) would look for invoices_job_order_id_foreign and fail on
 * PostgreSQL only, so every object whose name still says port_call is renamed as well.
 */
return new class extends Migration
{
    /** The tables after the rename: the one renamed, and the two whose foreign key points at it. */
    private const TABLES = ['job_orders', 'follow_ups', 'invoices'];

    public function up(): void
    {
        Schema::rename('port_calls', 'job_orders');
        Schema::table('follow_ups', fn (Blueprint $table) => $table->renameColumn('port_call_id', 'job_order_id'));
        Schema::table('invoices', fn (Blueprint $table) => $table->renameColumn('port_call_id', 'job_order_id'));

        $this->renameObjects('port_call', 'job_order');
    }

    public function down(): void
    {
        $this->renameObjects('job_order', 'port_call');

        Schema::table('invoices', fn (Blueprint $table) => $table->renameColumn('job_order_id', 'port_call_id'));
        Schema::table('follow_ups', fn (Blueprint $table) => $table->renameColumn('job_order_id', 'port_call_id'));
        Schema::rename('job_orders', 'port_calls');
    }

    /** Rename every index and constraint on self::TABLES whose name contains $from, then prove none is left. */
    private function renameObjects(string $from, string $to): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $grammar = DB::getQueryGrammar();

            // Constraints first: renaming a primary-key constraint renames its index too.
            foreach ($this->pgConstraints() as $row) {
                if (str_contains($row->name, $from)) {
                    DB::statement(sprintf(
                        'alter table %s rename constraint %s to %s',
                        $grammar->wrapTable($row->table_name),
                        $grammar->wrap($row->name),
                        $grammar->wrap(str_replace($from, $to, $row->name)),
                    ));
                }
            }

            foreach ($this->pgIndexes() as $name) {
                if (str_contains($name, $from)) {
                    DB::statement(sprintf('alter index %s rename to %s', $grammar->wrap($name), $grammar->wrap(str_replace($from, $to, $name))));
                }
            }
        } else {
            // SQLite (the test suite): foreign keys are unnamed, so only indexes carry the old name. getIndexes() also lists
            // the primary key, as sqlite_autoindex_<table>_N with primary = true: it follows the table name by itself, and
            // renameIndex() refuses it ("SQLite does not support altering primary keys"). down() runs while the table is
            // still job_orders, so without the skip it would stop half-way, here and in allNames().
            foreach (self::TABLES as $table) {
                foreach (Schema::getIndexes($table) as $index) {
                    if (! $index['primary'] && str_contains($index['name'], $from)) {
                        Schema::table($table, fn (Blueprint $t) => $t->renameIndex($index['name'], str_replace($from, $to, $index['name'])));
                    }
                }
            }
        }

        $left = array_values(array_filter($this->allNames(), fn (string $name) => str_contains($name, $from)));

        if ($left !== []) {
            throw new RuntimeException("Still named after {$from}: ".implode(', ', $left));
        }
    }

    /** @return list<object{table_name: string, name: string}> */
    private function pgConstraints(): array
    {
        return DB::select(
            'select t.relname as table_name, c.conname as name from pg_constraint c '
            .'join pg_class t on t.oid = c.conrelid join pg_namespace n on n.oid = t.relnamespace '
            .'where n.nspname = current_schema() and t.relname::text = any(?::text[])',
            ['{'.implode(',', self::TABLES).'}'],
        );
    }

    /** @return list<string> */
    private function pgIndexes(): array
    {
        return array_column(DB::select(
            'select indexname from pg_indexes where schemaname = current_schema() and tablename::text = any(?::text[])',
            ['{'.implode(',', self::TABLES).'}'],
        ), 'indexname');
    }

    /** @return list<string> */
    private function allNames(): array
    {
        if (DB::getDriverName() === 'pgsql') {
            return [...array_column($this->pgConstraints(), 'name'), ...$this->pgIndexes()];
        }

        return collect(self::TABLES)
            ->flatMap(fn (string $t) => array_column(array_filter(Schema::getIndexes($t), fn (array $i) => ! $i['primary']), 'name'))
            ->all();
    }
};
