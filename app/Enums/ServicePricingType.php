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
}
