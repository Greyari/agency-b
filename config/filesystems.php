<?php

/**
 * ============================================================================
 *
 * @file config/filesystems.php
 *
 * @description Konfigurasi disk penyimpanan berkas (`local`, `public`, `s3`,
 *              dan `azure` Blob Storage untuk lampiran job sheet & arsip audit).
 * ============================================================================
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    | Disk for job sheet attachments (App\Support\AttachmentStorage): "azure" in
    | production; falls back to "local" with a warning when the Azure settings are empty.
    */

    'attachments' => env('ATTACHMENT_DISK', 'azure'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // azure-oss/storage-blob-laravel. A connection string, or else the account name and
        // key; never both, because the driver refuses a connection string combined with
        // an account name or key.
        'azure' => [
            'driver' => 'azure-storage-blob',
            'container' => env('AZURE_STORAGE_CONTAINER'),
            ...(filled(env('AZURE_STORAGE_CONNECTION_STRING'))
                ? ['connection_string' => env('AZURE_STORAGE_CONNECTION_STRING')]
                : [
                    'credential' => 'shared_key',
                    'account_name' => env('AZURE_STORAGE_NAME'),
                    'account_key' => env('AZURE_STORAGE_KEY'),
                ]),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
