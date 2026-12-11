<?php

/**
 * ============================================================================
 *
 * @file routes/api.php
 *
 * @description Definisi seluruh endpoint RESTful API v1 (`/api/v1/*`) untuk
 *              aplikasi manajemen keagenan kapal, job order, invoice, dan audit.
 *
 * ALUR KERJA RUTE (API ROUTING FLOW):
 * 1. Rute Publik:
 *    - GET  `/api/v1/health`                                  : Probe kesehatan & build SHA.
 *    - GET  `/api/v1/job-order-item-attachments/{id}/file`    : Unduhan lampiran bertanda tangan relatif.
 * 2. Autentikasi & Sesi (`/api/v1/auth/*`):
 *    - Login & refresh token publik dengan rate limiting khusus.
 *    - Logout, profil, ganti password, dan manajemen sesi aktif (`auth:api`, `session.touch`).
 * 3. Rute Terproteksi (`auth:api`, `session.touch`, `password.changed`):
 *    - Seluruh role terautentikasi dapat membaca (READ) data operasional & referensi.
 *    - Seluruh operasi tulis (WRITE) dijaga oleh middleware kapabilitas `can_do:<capability>`.
 *    - Pemetaan role-ke-kapabilitas berasal dari `config/permissions.php` dan matrix `app_settings`.
 * ============================================================================
 */

use App\Http\Controllers\Api\AgencyVesselController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankAccountController;
use App\Http\Controllers\Api\BillingSheetSyncController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\CompanyProfileController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InvoiceActivityController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceLineCategoryController;
use App\Http\Controllers\Api\InvoicePaymentController;
use App\Http\Controllers\Api\JobOrderController;
use App\Http\Controllers\Api\JobOrderCrewController;
use App\Http\Controllers\Api\JobOrderItemAttachmentController;
use App\Http\Controllers\Api\JobOrderItemController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\QuotationController;
use App\Http\Controllers\Api\ServiceItemController;
use App\Http\Controllers\Api\ServiceItemPriceController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\UserBatchController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserImportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agency API v1  (all prefixed with /api/v1)
|--------------------------------------------------------------------------
| Self-contained (owner decision 2026-07-15): no Master Data in the request
| path — clients live in the local `clients` table. Every authenticated role
| can READ everything; WRITES are gated by capability (`can_do:<capability>`),
| and which roles hold which capability is config/permissions.php plus the
| matrix an administrator saves on the Roles screen — see PermissionRegistry.
*/

Route::prefix('v1')->middleware('throttle:api')->group(function () {

    // Deploy gate and uptime probe: proves the database answers and names the build that
    // answered. Public on purpose — see HealthController.
    Route::get('health', HealthController::class)->middleware('throttle:60,1');

    // A job-sheet item's receipt. No bearer token: the browser opens this in a new tab, so the 5-minute
    // signature issued by the authenticated download endpoint is the credential. Relative, because the
    // URL is built against the SPA origin.
    Route::get('job-order-item-attachments/{itemAttachment}/file', [JobOrderItemAttachmentController::class, 'file'])
        ->whereUuid('itemAttachment')
        ->middleware('signed:relative')
        ->name('job-item-attachments.file');

    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1');
        Route::post('refresh', [AuthController::class, 'refresh'])->middleware('throttle:40,1');

        // Reachable even while a temporary password is still pending: these are how it gets replaced.
        Route::middleware(['auth:api', 'session.touch'])->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::put('profile', [AuthController::class, 'updateProfile']);
            Route::post('change-password', [AuthController::class, 'changePassword']);

            Route::get('sessions', [SessionController::class, 'index']);
            Route::post('sessions/revoke-others', [SessionController::class, 'revokeOthers']);
            Route::delete('sessions/{session}', [SessionController::class, 'destroy']);
        });
    });

    Route::middleware(['auth:api', 'session.touch', 'password.changed'])->group(function () {

        Route::get('dashboard', [DashboardController::class, 'index']);

        /* ── Clients (local) ──────────────────────────────────────────────── */
        Route::get('clients', [ClientController::class, 'index']);
        Route::post('clients', [ClientController::class, 'store'])->middleware('can_do:clients.manage');
        Route::put('clients/{client}', [ClientController::class, 'update'])->middleware('can_do:clients.manage');
        Route::delete('clients/{client}', [ClientController::class, 'destroy'])->middleware('can_do:clients.delete');

        /* ── Job orders ───────────────────────────────────────────────────── */
        // Users a job order can name as PIC. Registered before {jobOrder} so the path is not read as an id.
        Route::get('job-orders/pic-options', [JobOrderController::class, 'picOptions'])->middleware('can_do:joborders.manage');
        Route::prefix('job-orders')->group(function () {
            Route::get('/', [JobOrderController::class, 'index']);
            // whereUuid on every route of the group: a malformed id is a 404, where PostgreSQL would fail the binding query
            // with 22P02 (a 500) and a constraint on some of the methods only would answer the others with a 405.
            Route::get('{jobOrder}', [JobOrderController::class, 'show'])->whereUuid('jobOrder');
            Route::get('{jobOrder}/billing-summary', [JobOrderController::class, 'billingSummary'])->whereUuid('jobOrder');
            Route::post('/', [JobOrderController::class, 'store'])->middleware('can_do:joborders.manage');
            Route::put('{jobOrder}', [JobOrderController::class, 'update'])->whereUuid('jobOrder')->middleware('can_do:joborders.manage');
            Route::post('{jobOrder}/status', [JobOrderController::class, 'setStatus'])->whereUuid('jobOrder')->middleware('can_do:joborders.manage');
            Route::post('{jobOrder}/follow-ups', [JobOrderController::class, 'addFollowUp'])->whereUuid('jobOrder')->middleware('can_do:joborders.manage');
            Route::delete('{jobOrder}', [JobOrderController::class, 'destroy'])->whereUuid('jobOrder')->middleware('can_do:joborders.delete');

            /* ── Job sheet & crew roster ─────────────────────────────────── */
            // Everyone reads it. Adding needs jobitems.create; the item PUT (below) is open to anyone who holds either field
            // group and the controller decides, key by key, which of them a caller may send (JobOrderItemController::assertGroups).
            Route::get('{jobOrder}/items', [JobOrderItemController::class, 'index'])->whereUuid('jobOrder');
            Route::post('{jobOrder}/items', [JobOrderItemController::class, 'store'])->whereUuid('jobOrder')->middleware('can_do:jobitems.create');
            Route::put('{jobOrder}/items/reorder', [JobOrderItemController::class, 'reorder'])->whereUuid('jobOrder')->middleware('can_do:jobitems.create');

            Route::get('{jobOrder}/crew', [JobOrderCrewController::class, 'index'])->whereUuid('jobOrder');
            Route::post('{jobOrder}/crew', [JobOrderCrewController::class, 'store'])->whereUuid('jobOrder')->middleware('can_do:jobitems.create');

            Route::post('{jobOrder}/sync-billing-sheet', [BillingSheetSyncController::class, 'sync'])->whereUuid('jobOrder')->middleware('can_do:invoices.manage');
            Route::get('{jobOrder}/billing-diff', [BillingSheetSyncController::class, 'diff'])->whereUuid('jobOrder');
        });

        Route::put('job-order-crew/{crew}', [JobOrderCrewController::class, 'update'])->whereUuid('crew')->middleware('can_do:jobitems.create');
        Route::delete('job-order-crew/{crew}', [JobOrderCrewController::class, 'destroy'])->whereUuid('crew')->middleware('can_do:jobitems.create');

        Route::put('job-order-items/{jobOrderItem}', [JobOrderItemController::class, 'update'])->whereUuid('jobOrderItem');
        Route::delete('job-order-items/{jobOrderItem}', [JobOrderItemController::class, 'destroy'])->whereUuid('jobOrderItem')->middleware('can_do:jobitems.create');

        // Receipts behind a cost: every team attaches them, but opening one is for costs.view or the uploader (the controller).
        Route::post('job-order-items/{jobOrderItem}/attachments', [JobOrderItemAttachmentController::class, 'store'])->whereUuid('jobOrderItem')->middleware('can_do:attachments.manage');
        Route::get('job-order-item-attachments/{itemAttachment}/download', [JobOrderItemAttachmentController::class, 'downloadUrl'])->whereUuid('itemAttachment');
        Route::delete('job-order-item-attachments/{itemAttachment}', [JobOrderItemAttachmentController::class, 'destroy'])->whereUuid('itemAttachment')->middleware('can_do:attachments.manage');

        /* ── Invoices ─────────────────────────────────────────────────────── */
        // whereUuid: a malformed id is a 404; on PostgreSQL the binding query would fail with 22P02 (a 500).
        Route::get('invoices/export', [ExportController::class, 'export']);
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::post('invoices', [InvoiceController::class, 'store'])->middleware('can_do:invoices.manage');
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->whereUuid('invoice');
        Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->whereUuid('invoice')->middleware('can_do:invoices.manage');
        Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->whereUuid('invoice')->middleware('can_do:invoices.delete');
        Route::get('invoices/{invoice}/activities', [InvoiceActivityController::class, 'index'])->whereUuid('invoice');
        Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->whereUuid('invoice');
        Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->whereUuid('invoice')->middleware('can_do:invoices.issue');
        Route::post('invoices/{invoice}/mark-paid', [InvoiceController::class, 'markPaid'])->whereUuid('invoice')->middleware('can_do:invoices.issue');
        Route::post('invoices/{invoice}/revise', [InvoiceController::class, 'revise'])->whereUuid('invoice')->middleware('can_do:invoices.revise');
        Route::post('invoices/{invoice}/versions', [InvoiceController::class, 'createVersion'])->whereUuid('invoice')->middleware('can_do:invoices.manage');
        Route::get('invoices/{invoice}/payments', [InvoicePaymentController::class, 'index'])->whereUuid('invoice');
        Route::post('invoices/{invoice}/payments', [InvoicePaymentController::class, 'store'])->whereUuid('invoice')->middleware('can_do:invoices.issue');
        Route::delete('invoice-payments/{payment}', [InvoicePaymentController::class, 'destroy'])->whereUuid('payment')->middleware('can_do:invoices.issue');

        /* ── Billing settings ─────────────────────────────────────────────── */
        // Printed on every invoice, so every role reads them (Finance sees which account an issue will use); writing is settings.billing.
        Route::get('bank-accounts', [BankAccountController::class, 'index']);
        Route::post('bank-accounts', [BankAccountController::class, 'store'])->middleware('can_do:settings.billing');
        Route::put('bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])->whereUuid('bankAccount')->middleware('can_do:settings.billing');
        Route::delete('bank-accounts/{bankAccount}', [BankAccountController::class, 'destroy'])->whereUuid('bankAccount')->middleware('can_do:settings.billing');
        Route::get('settings/company-profile', [CompanyProfileController::class, 'show']);
        Route::put('settings/company-profile', [CompanyProfileController::class, 'update'])->middleware('can_do:settings.billing');

        /* ── Local vessel registry ────────────────────────────────────────── */
        Route::get('vessels', [AgencyVesselController::class, 'index']);
        Route::get('vessels/{vessel}/history', [AgencyVesselController::class, 'history'])->whereUuid('vessel');
        Route::post('vessels', [AgencyVesselController::class, 'store'])->middleware('can_do:vessels.create');
        Route::put('vessels/{id}', [AgencyVesselController::class, 'update'])->middleware('can_do:vessels.manage');
        Route::delete('vessels/{id}', [AgencyVesselController::class, 'destroy'])->middleware('can_do:vessels.manage');

        /* ── Categories ───────────────────────────────────────────────────── */
        Route::get('invoice-line-categories', [InvoiceLineCategoryController::class, 'index']);
        Route::post('invoice-line-categories', [InvoiceLineCategoryController::class, 'store'])->middleware('can_do:categories.manage');
        // whereUuid: a malformed id is a 404; on PostgreSQL the lookup would fail with 22P02 (a 500).
        Route::put('invoice-line-categories/{id}', [InvoiceLineCategoryController::class, 'update'])->whereUuid('id')->middleware('can_do:categories.manage');
        Route::delete('invoice-line-categories/{id}', [InvoiceLineCategoryController::class, 'destroy'])->whereUuid('id')->middleware('can_do:categories.manage');

        /* ── Service catalog (B4) ─────────────────────────────────────────── */
        // Everyone signed in reads it; writing needs catalog.manage. The uuid constraint makes a malformed id a 404:
        // on PostgreSQL the binding query would otherwise fail with 22P02 (a 500).
        Route::get('service-items', [ServiceItemController::class, 'index']);
        Route::post('service-items', [ServiceItemController::class, 'store'])->middleware('can_do:catalog.manage');
        Route::put('service-items/{item}', [ServiceItemController::class, 'update'])->whereUuid('item')->middleware('can_do:catalog.manage');
        Route::delete('service-items/{item}', [ServiceItemController::class, 'destroy'])->whereUuid('item')->middleware('can_do:catalog.manage');
        Route::get('service-items/{item}/prices', [ServiceItemPriceController::class, 'index'])->whereUuid('item');
        Route::post('service-items/{item}/prices', [ServiceItemPriceController::class, 'store'])->whereUuid('item')->middleware('can_do:catalog.manage');
        Route::get('service-items/{item}/price-quote', [ServiceItemController::class, 'priceQuote'])->whereUuid('item');
        Route::put('service-item-prices/{price}', [ServiceItemPriceController::class, 'update'])->whereUuid('price')->middleware('can_do:catalog.manage');
        Route::delete('service-item-prices/{price}', [ServiceItemPriceController::class, 'destroy'])->whereUuid('price')->middleware('can_do:catalog.manage');

        /* ── General quotation (live catalog + BP Batam tariff schedule) ──── */
        Route::get('quotation/preview', [QuotationController::class, 'preview']);
        Route::get('quotation/pdf', [QuotationController::class, 'pdf']);

        /* ── Audit trail (read-only: no route updates or deletes a row) ───── */
        Route::middleware('can_do:audit.view')->prefix('audit')->group(function () {
            Route::get('logs', [AuditLogController::class, 'index']);
            Route::get('events', [AuditLogController::class, 'events']);
            Route::post('exports', [AuditLogController::class, 'export']);
            Route::get('exports/{export}', [AuditLogController::class, 'exportStatus']);
            Route::get('exports/{export}/download', [AuditLogController::class, 'exportDownload']);
            Route::get('settings', [AuditLogController::class, 'settings']);
            Route::put('settings', [AuditLogController::class, 'updateSettings']);
        });

        /* ── Role × capability matrix ─────────────────────────────────────── */
        Route::get('admin/permissions', [PermissionController::class, 'index'])->middleware('can_do:roles.manage');
        Route::put('admin/permissions', [PermissionController::class, 'update'])->middleware('can_do:roles.manage');

        /* ── Operator accounts ────────────────────────────────────────────── */
        Route::middleware('can_do:users.manage')->group(function () {
            // Fixed paths before anything that could read them as an id.
            Route::get('users/export', [UserController::class, 'export']);
            Route::get('users/import/template', [UserImportController::class, 'template']);
            Route::post('users/import', [UserImportController::class, 'store']);
            Route::post('users/batch', [UserBatchController::class, 'store']);

            Route::get('users', [UserController::class, 'index']);
            Route::post('users', [UserController::class, 'store']);
            Route::put('users/{user}', [UserController::class, 'update']);

            Route::get('users/{user}/sessions', [SessionController::class, 'userIndex']);
            Route::delete('users/{user}/sessions', [SessionController::class, 'userDestroyAll']);
            Route::delete('users/{user}/sessions/{session}', [SessionController::class, 'userDestroy']);
        });
    });
});
