<?php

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
