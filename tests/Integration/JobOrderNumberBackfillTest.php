<?php

namespace Tests\Integration;

use App\Models\AgencyVessel;
use App\Services\DocumentNumbers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

final class JobOrderNumberBackfillTest extends PostgresTestCase
{
    use RefreshDatabase;

    public function test_existing_job_orders_are_numbered_per_business_year_oldest_first(): void
    {
        $migration = require database_path('migrations/2026_10_29_100004_add_jo_number_to_job_orders.php');
        $migration->down();
        DB::table('document_counters')->where('scope', DocumentNumbers::JOB_ORDER)->delete();

        $vessel = AgencyVessel::create(['name' => 'MV BACKFILL']);

        // Ids in REVERSE date order: a backfill that forgets ORDER BY created_at numbers them wrongly.
        $rows = [
            '0199ffff-0000-7000-8000-000000000001' => ['2026-03-01 02:00:00', null, '0003/AST.JO/2026'],
            '0199ffff-0000-7000-8000-000000000002' => ['2026-01-10 02:00:00', null, '0002/AST.JO/2026'],
            // 17:30 UTC on 31 Dec is 00:30 WIB on 1 Jan: the first job order of 2026, not the last of 2025.
            '0199ffff-0000-7000-8000-000000000003' => ['2025-12-31 17:30:00', null, '0001/AST.JO/2026'],
            // A deleted job order is numbered too: the column becomes NOT NULL for every row.
            '0199ffff-0000-7000-8000-000000000004' => ['2025-07-01 02:00:00', '2025-08-01 00:00:00', '0002/AST.JO/2025'],
            '0199ffff-0000-7000-8000-000000000005' => ['2025-06-01 02:00:00', null, '0001/AST.JO/2025'],
        ];

        foreach ($rows as $id => [$createdAt, $deletedAt]) {
            DB::table('job_orders')->insert([
                'id' => $id, 'agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => 'departed',
                'created_at' => $createdAt, 'updated_at' => $createdAt, 'deleted_at' => $deletedAt,
            ]);
        }

        $migration->up();

        foreach ($rows as $id => [, , $expected]) {
            $this->assertSame($expected, DB::table('job_orders')->where('id', $id)->value('jo_number'), "job order {$id}");
        }

        $this->assertSame(2, (int) DB::table('document_counters')->where(['scope' => 'job_order', 'year' => 2025])->value('last'));
        $this->assertSame(3, (int) DB::table('document_counters')->where(['scope' => 'job_order', 'year' => 2026])->value('last'));

        $this->expectException(QueryException::class); // NOT NULL is back
        DB::table('job_orders')->insert([
            'id' => '0199ffff-0000-7000-8000-000000000009', 'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name, 'status' => 'enquiry', 'jo_number' => null,
        ]);
    }
}
