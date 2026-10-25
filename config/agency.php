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

];
