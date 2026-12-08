<?php

namespace App\Models;

/**
 * ============================================================================
 * Class InvoiceLineCategory
 * ============================================================================
 * Deskripsi: Model Eloquent untuk kategori baris tagihan & katalog layanan
 *            (seperti Port Charges, Agency Fee, Launch Boat, dll.).
 * ============================================================================
 */
class InvoiceLineCategory extends BaseModel
{
    // ============================================================================
    // 1. KONFIGURASI ATRIBUT (ATTRIBUTES)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['name'];
}
