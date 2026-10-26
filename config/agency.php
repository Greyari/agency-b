<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Real invoices imported from PT. AST workbooks (agency:import-sample-data)
    |--------------------------------------------------------------------------
    |
    | The workbooks themselves hold personal data and never enter git: they are
    | uploaded to imports/ on the attachments disk (Blob agency-invoices/imports/ on
    | Azure) and read from there. What cannot be read from the sheet is an owner
    | decision recorded here (2026-10-25): which sheet is the invoice, the number when
    | the sheet does not print one, the type, and the statuses.
    |
    | Adding an invoice later (e.g. YEW CHOON once its real number is known) means one
    | more entry; the command skips every invoice that already exists.
    */

    'sample_invoices' => [
        [
            'file' => '0376-AST.INV.V.2026 - MACDOW 5.xlsx',
            'sheet' => 'Sheet1 (2)',
            // The sheet prints no number; this one comes from the file name, confirmed by the owner.
            'invoice_number' => '0376/AST.INV/V/2026',
            'type' => 'proforma',
            'status' => 'sent',
            'port_call_status' => 'departed',
        ],
        [
            'file' => '0354.AST.INV.IV.2026 - TAHA ASSAFA.xlsx',
            'sheet' => 'Sheet1 (2)',
            // Printed on the sheet; the file name says IV, the sheet says V.
            'invoice_number' => '0354/AST.INV/V/2026',
            'type' => 'final',
            'status' => 'sent',
            'port_call_status' => 'departed',
        ],
    ],

    // Folder on the attachments disk the workbooks are read from.
    'import_path' => 'imports',

    // In production the command runs only when given this value (IMPORT_CONFIRM in the
    // container entrypoint). It is not a secret, just proof the run was meant.
    'import_confirm_token' => 'import-ast-samples-2026',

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
