<?php

/**
 * ============================================================================
 *
 * @file config/permissions.php
 *
 * @description Sumber kebenaran tunggal (single source of truth) untuk daftar
 *              kapabilitas RBAC dan role default pemegangnya (`Admin`, `Ops`, `Finance`, `PR`).
 *
 * ALUR KERJA (RBAC CAPABILITY MATRIX):
 * 1. Rute API meminta kapabilitas via middleware `can_do:<capability>`.
 * 2. `PermissionRegistry` menggabungkan konfigurasi default ini dengan matrix
 *    yang disimpan administrator pada tabel `app_settings`.
 * 3. Guard rail mutlak: `Admin` selalu memegang semua kapabilitas, dan kapabilitas
 *    berlabel `locked` tidak dapat didelegasikan ke role lain.
 * ============================================================================
 */

use App\Models\User;

/*
|--------------------------------------------------------------------------
| Capabilities and which roles hold them by default
|--------------------------------------------------------------------------
|
| This file is the SINGLE source of truth for "who may do what": routes ask for a capability
| (`->middleware('can_do:invoices.manage')`), the SPA gets the caller's capability list from /auth/me and
| shows the matrix on the Roles screen. Defaults reproduce the owner's two-team model (2026-07-15):
| Ops runs the board, clients and vessels; Finance runs invoices; PR raises requests; everyone reads everything.
|
| An administrator may regrant a capability to another role from the Roles screen; the saved matrix lives in
| app_settings and overrides these defaults. Two guard rails are not negotiable:
|   - Admin always holds every capability (the matrix cannot lock the last administrator out);
|   - `locked` capabilities (user, audit and role administration) are Admin-only and cannot be regranted.
|
| `group` and `label` are English fallbacks; the SPA translates by capability key.
*/

return [

    'roles' => User::ROLES,

    'capabilities' => [
        'clients.manage' => ['group' => 'Operations', 'label' => 'Create and edit clients', 'roles' => ['Admin', 'Ops']],
        'clients.delete' => ['group' => 'Operations', 'label' => 'Delete clients', 'roles' => ['Admin']],
        'joborders.manage' => ['group' => 'Operations', 'label' => 'Create and edit job orders, follow-ups and status', 'roles' => ['Admin', 'Ops']],
        'joborders.delete' => ['group' => 'Operations', 'label' => 'Delete job orders', 'roles' => ['Admin']],
        'jobitems.create' => ['group' => 'Operations', 'label' => 'Add and edit job sheet items', 'roles' => ['Admin', 'Ops', 'PR']],
        'vessels.create' => ['group' => 'Operations', 'label' => 'Add vessels', 'roles' => ['Admin', 'Ops']],
        'vessels.manage' => ['group' => 'Operations', 'label' => 'Edit and delete vessels', 'roles' => ['Admin']],

        'invoices.manage' => ['group' => 'Finance', 'label' => 'Create and edit draft invoices', 'roles' => ['Admin', 'Finance']],
        'invoices.delete' => ['group' => 'Finance', 'label' => 'Delete draft invoices', 'roles' => ['Admin']],
        'invoices.issue' => ['group' => 'Finance', 'label' => 'Issue invoices and mark them paid', 'roles' => ['Admin', 'Finance']],
        'invoices.revise' => ['group' => 'Finance', 'label' => 'Revise issued invoices', 'roles' => ['Admin', 'Finance']],
        'attachments.manage' => ['group' => 'Finance', 'label' => 'Upload and delete job sheet attachments', 'roles' => ['Admin', 'Ops', 'Finance', 'PR']],
        'reports.view' => ['group' => 'Finance', 'label' => 'View revenue, profit and executive reports', 'roles' => ['Admin', 'Finance']],
        'jobitems.price' => ['group' => 'Finance', 'label' => 'Enter cost and change prices on job sheet items', 'roles' => ['Admin', 'Finance']],
        'costs.view' => ['group' => 'Finance', 'label' => 'See cost, fee, margin and profit', 'roles' => ['Admin', 'Finance']],

        'categories.manage' => ['group' => 'Reference data', 'label' => 'Manage invoice-line categories', 'roles' => ['Admin']],
        'catalog.manage' => ['group' => 'Reference data', 'label' => 'Manage the service catalog and its prices', 'roles' => ['Admin', 'Finance']],

        'users.manage' => ['group' => 'Administration', 'label' => 'Manage users, sessions, imports and batch actions', 'roles' => ['Admin'], 'locked' => true],
        'audit.view' => ['group' => 'Administration', 'label' => 'View and export the audit trail', 'roles' => ['Admin'], 'locked' => true],
        'roles.manage' => ['group' => 'Administration', 'label' => 'View and edit the role permission matrix', 'roles' => ['Admin'], 'locked' => true],
        'settings.billing' => ['group' => 'Administration', 'label' => 'Manage bank accounts and the company profile', 'roles' => ['Admin']],
    ],

];
