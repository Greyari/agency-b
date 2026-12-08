<?php

namespace Tests\Integration;

use App\Models\AgencyVessel;
use App\Models\JobOrder;
use App\Services\DocumentNumbers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class JobOrderNumberBackfillTest
 * ============================================================================
 * Deskripsi: Memverifikasi pada PostgreSQL bahwa kolom `job_orders.jo_number`
 * bersifat NOT NULL & unik serta penomoran per tahun bisnis (WIB) mengikuti
 * penghitung atomik `document_counters`.
 * ============================================================================
 */
final class JobOrderNumberBackfillTest extends PostgresTestCase
{
    use RefreshDatabase;

    public function test_job_orders_receive_sequential_numbers_per_wib_business_year_and_enforce_not_null(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV NUMBERING PG']);

        // 17:30 UTC pada 31 Des = 00:30 WIB pada 1 Jan tahun berikutnya
        $crossYear = Carbon::parse('2025-12-31 17:30:00', 'UTC');
        $year2026 = DocumentNumbers::yearOf($crossYear);
        $this->assertSame(2026, $year2026);

        $first = JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'status' => 'enquiry',
        ]);
        $second = JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'status' => 'ongoing',
        ]);

        $this->assertNotSame($first->jo_number, $second->jo_number);
        $currentYear = DocumentNumbers::yearOf(now());
        $this->assertSame(2, (int) DB::table('document_counters')->where(['scope' => DocumentNumbers::JOB_ORDER, 'year' => $currentYear])->value('last'));

        // Pastikan kolom jo_number wajib diisi (NOT NULL) pada tingkat database PostgreSQL
        $this->expectException(QueryException::class);
        DB::table('job_orders')->insert([
            'id' => '0199ffff-0000-7000-8000-000000000009',
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'status' => 'enquiry',
            'jo_number' => null,
        ]);
    }
}
