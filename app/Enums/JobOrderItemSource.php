<?php

namespace App\Enums;

/**
 * ============================================================================
 * Enum JobOrderItemSource
 * ============================================================================
 * Deskripsi: Sumber asal item pada job sheet: bagian dari kontrak klien
 *            (`contract`) atau permintaan tambahan (`by_request`).
 * ============================================================================
 */
enum JobOrderItemSource: string
{
    /** Item berasal dari cakupan kontrak standar klien. */
    case Contract = 'contract';

    /** Item ditambahkan berdasarkan permintaan khusus / ad-hoc di lapangan. */
    case ByRequest = 'by_request';
}
