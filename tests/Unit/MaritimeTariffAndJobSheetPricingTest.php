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
        $this->assertStringContainsString('1 x 1,993 GR (Gross Ton) x USD 0.141 x 100% (10d)', (string) $result['formula_text']);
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

    public function test_multiplier_pct_scales_all_four_maritime_formulas_and_formats_gr_gross_ton_text(): void
    {
        $pricing = new JobSheetPricing(new MaritimeTariff);

        $gtBlock = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'config' => ['rate_per_gt' => '0.141', 'period_days' => 10],
            'params' => ['days' => 10, 'multiplier_pct' => 50],
        ]);
        $this->assertSame('140.51', $gtBlock['billing_amount']);
        $this->assertStringContainsString('1 x 1,993 GR (Gross Ton) x USD 0.141 x 50% (10d)', (string) $gtBlock['formula_text']);

        $pilot = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'config' => ['fixed_fee' => '227.00', 'var_rate' => '0.045', 'min_per_trip' => '100.00'],
            'params' => ['trips' => 2, 'multiplier_pct' => 80],
        ]);
        // 2 * (227 + 0.045 * 1993) = 633.37; * 80% = 506.696 => 506.70
        $this->assertSame('506.70', $pilot['billing_amount']);
        $this->assertStringContainsString(
            'Fixed Tariff : 2 x USD 227.00 x 80% + Variable Tariff : 2 x 1,993 GR (Gross Ton) x 0.045 x 80%',
            (string) $pilot['formula_text']
        );

        $vts = $pricing->compute(ServicePricingType::TieredGtFlat, [
            'currency' => 'USD',
            'gt' => '2000.00',
            'trade_type' => 'foreign',
            'params' => ['qty' => 1, 'multiplier_pct' => 50],
        ]);
        $this->assertSame('22.50', $vts['billing_amount']);
        $this->assertStringContainsString('2,000 GR (Gross Ton) (300 – 3,500 GT, Foreign): USD 45.00 x 1 x 50%', (string) $vts['formula_text']);

        $tug = $pricing->compute(ServicePricingType::TieredGtHourly, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'trade_type' => 'foreign',
            'exchange_rate' => '16000.000000',
            'params' => ['ways' => 2, 'hours' => 3.0, 'multiplier_pct' => 50],
        ]);
        // (3,062,400 + 120 * 1,993) * 4.34 * 50% / 16,000 = 447.774075 => 447.77
        $this->assertSame('447.77', $tug['billing_amount']);
        $this->assertStringContainsString('(IDR 3,062,400 + 120 x 1,993 GR (Gross Ton)) x 4.34 hrs x 50% / 16,000', (string) $tug['formula_text']);
    }

    public function test_third_party_deduction_reduces_total_with_note_and_clamps_at_zero(): void
    {
        $pricing = new JobSheetPricing(new MaritimeTariff);

        $fixed = $pricing->compute(ServicePricingType::FixedUnit, [
            'currency' => 'USD',
            'unit_price' => '1200.00',
            'qty' => '1',
            'params' => [
                'deduction_amount' => '500.00',
                'deduction_note' => 'Already invoiced to ASL Shipyard',
            ],
        ]);
        $this->assertSame('700.00', $fixed['billing_amount']);
        $this->assertStringContainsString('- USD 500.00 (Already invoiced to ASL Shipyard)', (string) $fixed['formula_text']);

        $clamped = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD',
            'gt' => '1993.00',
            'config' => ['rate_per_gt' => '0.141', 'period_days' => 10],
            'params' => [
                'days' => 10,
                'deduction_amount' => '9999.00',
                'deduction_note' => 'Paid directly',
            ],
        ]);
        $this->assertSame('0.00', $clamped['billing_amount']);
        $this->assertStringContainsString('- USD 9,999.00 (Paid directly)', (string) $clamped['formula_text']);
    }
}
