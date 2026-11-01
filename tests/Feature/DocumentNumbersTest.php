<?php

namespace Tests\Feature;

use App\Services\DocumentNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class DocumentNumbersTest extends TestCase
{
    use RefreshDatabase;

    private function numbers(): DocumentNumbers
    {
        return app(DocumentNumbers::class);
    }

    public function test_each_scope_and_year_counts_from_one_on_its_own(): void
    {
        $this->assertSame(1, $this->numbers()->next(DocumentNumbers::JOB_ORDER, 2026));
        $this->assertSame(2, $this->numbers()->next(DocumentNumbers::JOB_ORDER, 2026));
        $this->assertSame(1, $this->numbers()->next(DocumentNumbers::JOB_ORDER, 2027));
        $this->assertSame(1, $this->numbers()->next('invoice', 2026));
        $this->assertSame(3, $this->numbers()->next(DocumentNumbers::JOB_ORDER, 2026));
    }

    public function test_a_caller_that_rolls_back_gives_its_number_back(): void
    {
        try {
            DB::transaction(function () {
                $this->assertSame(1, $this->numbers()->next(DocumentNumbers::JOB_ORDER, 2026));

                throw new RuntimeException('the job order write failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(1, $this->numbers()->next(DocumentNumbers::JOB_ORDER, 2026));
    }

    public function test_the_year_is_the_business_year_in_batam(): void
    {
        $this->assertSame(2026, DocumentNumbers::yearOf(Carbon::parse('2026-12-31 16:59:59', 'UTC')));
        $this->assertSame(2027, DocumentNumbers::yearOf(Carbon::parse('2026-12-31 17:00:00', 'UTC')));
        // 00:30 on 1 Jan in Singapore is still 23:30 on 31 Dec in Batam: WIB decides, not the caller's zone.
        $this->assertSame(2026, DocumentNumbers::yearOf(Carbon::parse('2027-01-01 00:30:00', 'Asia/Singapore')));
    }
}
