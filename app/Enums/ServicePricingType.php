<?php

namespace App\Enums;

/**
 * ============================================================================
 * Enum ServicePricingType
 * ============================================================================
 * Deskripsi: Skema perhitungan harga item pada katalog layanan. Disimpan sebagai
 *            enum kode karena setiap varian memiliki rumus aritmetika tersendiri
 *            pada penagihan job sheet (B5).
 * ============================================================================
 */
enum ServicePricingType: string
{
    /** Kuantitas dikali harga satuan (`quantity x unit_price`). */
    case FixedUnit = 'fixed_unit';

    /** Biaya vendor ditambah persentase fee (`vendor_cost x (1 + fee %)`). */
    case CostPlusPercent = 'cost_plus_percent';

    /** Nilai tagihan diisi manual oleh Finance tanpa daftar harga katalog. */
    case AdHoc = 'ad_hoc';

    /** Tarif berdasar blok hari per GT (mis. Portdues 10 hari dgn potongan hari dok & Lightdues 30 hari). */
    case GtBlockRate = 'gt_block_rate';

    /** Tarif tetap + variabel per GT per trip dengan batas minimum (mis. Pilotage/Pandu). */
    case FixedPlusGtMin = 'fixed_plus_gt_min';

    /** Tarif flat bertingkat menurut rentang GT & trade type (mis. VTS 3 band). */
    case TieredGtFlat = 'tiered_gt_flat';

    /** Tarif per jam bertingkat BP Batam 8-tier (Fixed + Var x GT x Jam, min 2.17 jam/way, konversi IDR->USD). */
    case TieredGtHourly = 'tiered_gt_hourly';

    /** Rumus matematika bebas (Custom Formula) memakai variabel kapal (GT, hari, trip, jam, qty). */
    case CustomFormula = 'custom_formula';

    /**
     * Menentukan apakah tipe harga ini menggunakan rumus tarif maritim otomatis.
     */
    public function isFormula(): bool
    {
        return in_array($this, [
            self::GtBlockRate,
            self::FixedPlusGtMin,
            self::TieredGtFlat,
            self::TieredGtHourly,
            self::CustomFormula,
        ], true);
    }

    /**
     * Menentukan apakah item bertipe ini dapat dihitung otomatis (bukan manual AdHoc).
     */
    public function isComputable(): bool
    {
        return $this !== self::AdHoc;
    }
}
