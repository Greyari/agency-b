<?php

namespace App\Enums;

/**
 * ============================================================================
 * Enum PriceSource
 * ============================================================================
 * Deskripsi: Menandai asal harga (atau persentase fee pada cost-plus) sebuah item
 *            job sheet. `client_price` dan `general_price` berasal dari katalog
 *            (`CatalogPricing`), sedangkan `manual` diinput/di-override langsung
 *            oleh operator dengan alasan tercatat.
 * ============================================================================
 */
enum PriceSource: string
{
    /** Harga khusus klien dari daftar harga katalog. */
    case ClientPrice = 'client_price';

    /** Harga umum (fallback) dari daftar harga katalog. */
    case GeneralPrice = 'general_price';

    /** Harga diisi atau di-override secara manual oleh pengguna. */
    case Manual = 'manual';
}
