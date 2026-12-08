<?php

namespace Tests\Unit;

use App\Enums\ServicePricingType;
use App\Models\AgencyVessel;
use App\Services\JobSheetPricing;
use App\Services\MaritimeTariff;
use PHPUnit\Framework\TestCase;

final class MaritimeTariffAndJobSheetPricingTest extends TestCase
{
    public function test_parse_numeric_grt_extracts_clean_numbers_only(): void
    {
        $this->assertSame('295.00', AgencyVessel::parseNumericGrt('295'));
        $this->assertSame('1698.00', AgencyVessel::parseNumericGrt('1,698 GT'));
        $this->assertSame('4956.50', AgencyVessel::parseNumericGrt(' 4,956.5 grt '));
        $this->assertNull(AgencyVessel::parseNumericGrt('TBD'));
        $this->assertNull(AgencyVessel::parseNumericGrt('295 / 1698'));
        $this->assertNull(AgencyVessel::parseNumericGrt(null));
    }

    public function test_convert_cost_divides_foreign_amount_by_exchange_rate_without_float_drift(): void
    {
        $pricing = new JobSheetPricing;

        $this->assertSame('39.01', $pricing->convertCost('644800.00', 'IDR', 'USD', '16527'));
        $this->assertSame('93.75', $pricing->convertCost('1500000.00', 'IDR', 'USD', '16000'));
        $this->assertSame('120.50', $pricing->convertCost('120.50', 'USD', 'USD', null));
        $this->assertNull($pricing->convertCost('1500000.00', 'IDR', 'USD', null));
    }

    public function test_gt_block_rate_subtracts_dock_days_and_applies_client_discount(): void
    {
        $pricing = new JobSheetPricing(new MaritimeTariff);

        $result = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'discount_pct' => '5.00',
            'dock_days_excluded' => 5,
            'config' => ['rate_per_gt' => '0.141', 'period_days' => 10],
            'params' => ['days' => 14],
        ]);

        // 14 - 5 = 9 billable days => 1 block of 10d => 1993 * 0.141 = 281.013 => * 0.95 = 266.96235 => 266.96
        $this->assertSame('266.96', $result['billing_amount']);
        $this->assertStringContainsString('1,993 GT x USD 0.141 x 1 period (10d)', (string) $result['formula_text']);
        $this->assertStringContainsString('excl. 5 dock days', (string) $result['formula_text']);
        $this->assertStringContainsString('after disc. 5%', (string) $result['formula_text']);
    }

    public function test_fixed_plus_gt_min_enforces_minimum_per_trip_and_calculates_above_floor(): void
    {
        $pricing = new JobSheetPricing(new MaritimeTariff);

        $small = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'qty' => '2.000',
            'config' => ['fixed_fee' => '227.00', 'var_rate' => '0.045', 'min_per_trip' => '520.00'],
            'params' => [],
        ]);
        $this->assertSame('1040.00', $small['billing_amount']);
        $this->assertStringContainsString('Min USD 520.00/trip', (string) $small['formula_text']);

        $large = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD',
            'gt' => '10000.00',
            'qty' => '2.000',
            'config' => ['fixed_fee' => '227.00', 'var_rate' => '0.045', 'min_per_trip' => '520.00'],
            'params' => [],
        ]);
        // (227 + 0.045 * 10000) * 2 = 677 * 2 = 1354.00
        $this->assertSame('1354.00', $large['billing_amount']);
        $this->assertStringNotContainsString('Min', (string) $large['formula_text']);
    }

    public function test_tiered_gt_flat_selects_vts_bands_by_gt(): void
    {
        $pricing = new JobSheetPricing(new MaritimeTariff);

        $band1 = $pricing->compute(ServicePricingType::TieredGtFlat, ['currency' => 'USD', 'gt' => '1993.00', 'trade_type' => 'foreign']);
        $band2 = $pricing->compute(ServicePricingType::TieredGtFlat, ['currency' => 'USD', 'gt' => '5500.00', 'trade_type' => 'foreign']);
        $band3 = $pricing->compute(ServicePricingType::TieredGtFlat, ['currency' => 'USD', 'gt' => '15000.00', 'trade_type' => 'foreign']);

        $this->assertSame('45.00', $band1['billing_amount']);
        $this->assertSame('60.00', $band2['billing_amount']);
        $this->assertSame('75.00', $band3['billing_amount']);
    }

    public function test_tiered_gt_hourly_applies_bp_batam_tiers_min_hours_per_way_and_idr_to_usd_fx(): void
    {
        $pricing = new JobSheetPricing(new MaritimeTariff);

        // Tier 1 (0 - 3,500 GT, Foreign): fixed 3,062,400 + 120 * 1993 = 3,301,560 IDR/hr
        // 2 ways * min 2.17 = 4.34 hrs (actual 3.0 hrs clamped to 4.34) => 14,328,770.40 IDR / 16000 = 895.55 USD
        $result = $pricing->compute(ServicePricingType::TieredGtHourly, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'trade_type' => 'foreign',
            'exchange_rate' => '16000.000000',
            'params' => ['ways' => 2, 'hours' => 3.0],
        ]);

        $this->assertSame('895.55', $result['billing_amount']);
        $this->assertStringContainsString('4.34 hrs', (string) $result['formula_text']);
        $this->assertStringContainsString('3,062,400', (string) $result['formula_text']);
    }
}
