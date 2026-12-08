<?php

/**
 * ============================================================================
 *
 * @file config/agency.php
 *
 * @description Konfigurasi khusus domain keagenan kapal (GeoIP offline, batas rate
 *              limit API, batas ekspor PDF invoice, serta retensi & ekspor audit).
 * ============================================================================
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Approximate location of a sign-in (active sessions screen)
    |--------------------------------------------------------------------------
    |
    | Offline only: an address is never sent to an external service. To enable place names, install
    | `geoip2/geoip2` and point GEOIP_DATABASE_PATH at a MaxMind GeoLite2-City .mmdb file. Without them a
    | public address shows as "Unknown"; private/loopback addresses always show as "Internal network".
    */
    'geoip' => [
        'database' => env('GEOIP_DATABASE_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | API rate limit
    |--------------------------------------------------------------------------
    |
    | Requests per minute per signed-in user (per address when anonymous). 60 is the production
    | value. It is an env setting only so the browser test suite, whose few shared accounts fire
    | far more than 60 requests a minute, can run against an isolated server without 429s.
    */
    'api_rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 60),

    /*
    | Set once, for the B6 release: the invoice rebuild migration refuses to delete sent or paid invoices without it.
    | Read through config because the entrypoint runs config:cache before migrate. See DEPLOYMENT.md, Rilis B6.
    */
    'invoice_rebuild_ack' => env('INVOICE_REBUILD_ACK'),

    /*
    | Most rows a PDF export of invoices may hold. The PDF is one line per invoice, built inside the request; past this the
    | caller is told to narrow the filters or export Excel. A plain value, not an env setting: the test run lowers it.
    */
    'invoice_pdf_export_limit' => 500,

    /*
    |--------------------------------------------------------------------------
    | Audit trail
    |--------------------------------------------------------------------------
    |
    | Retention is editable by an administrator (app_settings); these are the defaults used until they save one.
    | Rows older than the retention are written to a compressed archive file on the attachments disk and then
    | removed by `audit:archive` (scheduled daily). Admin actions are kept longer than ordinary activity.
    */
    'audit' => [
        'retention_days' => (int) env('AUDIT_RETENTION_DAYS', 365),
        'admin_retention_days' => (int) env('AUDIT_ADMIN_RETENTION_DAYS', 1095),
        'archive_path' => 'audit-archive',
        // Exports above this many rows are built by a queued job instead of inside the request.
        'sync_export_limit' => 2000,
    ],

];
