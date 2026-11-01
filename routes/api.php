<?php

use App\Http\Controllers\Api\AgencyVesselController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExecutiveDashboardController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InvoiceActivityController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceLineAttachmentController;
use App\Http\Controllers\Api\InvoiceLineController;
use App\Http\Controllers\Api\JobOrderController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\UserBatchController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserImportController;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use Illuminate\Http\Request;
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

    // Attachment bytes when they sit on the local disk. No bearer token: the browser opens
    // this in a new tab, so the 5-minute signature issued by the authenticated download
    // endpoint is the credential. Relative, because the URL is built against the SPA origin.
    Route::get('invoice-line-attachments/{attachment}/file', [InvoiceLineAttachmentController::class, 'file'])
        ->middleware('signed:relative')
        ->name('attachments.file');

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
        Route::get('dashboard/executive', [ExecutiveDashboardController::class, 'index'])->middleware('can_do:reports.view');

        /* ── Clients (local) ──────────────────────────────────────────────── */
        Route::get('clients', [ClientController::class, 'index']);
        Route::post('clients', [ClientController::class, 'store'])->middleware('can_do:clients.manage');
        Route::put('clients/{client}', [ClientController::class, 'update'])->middleware('can_do:clients.manage');
        Route::delete('clients/{client}', [ClientController::class, 'destroy'])->middleware('can_do:clients.delete');

        /* ── Job orders ───────────────────────────────────────────────────── */
        // Registered twice: under job-orders, and under the old port-calls URLs for ONE release (B3) so a
        // browser tab still running the previous SPA bundle keeps working while the API deploys. Remove the
        // port-calls registration in B4. Both use {jobOrder}: implicit binding matches by parameter name.
        $jobOrderRoutes = function (): void {
            Route::get('/', [JobOrderController::class, 'index']);
            Route::post('/', [JobOrderController::class, 'store'])->middleware('can_do:joborders.manage');
            Route::put('{jobOrder}', [JobOrderController::class, 'update'])->middleware('can_do:joborders.manage');
            Route::post('{jobOrder}/status', [JobOrderController::class, 'setStatus'])->middleware('can_do:joborders.manage');
            Route::post('{jobOrder}/follow-ups', [JobOrderController::class, 'addFollowUp'])->middleware('can_do:joborders.manage');
            // PR (and Ops, who also raise them) writes requests onto the job order's draft.
            Route::post('{jobOrder}/requests', [InvoiceLineController::class, 'storeRequest'])->middleware('can_do:requests.create');
            Route::delete('{jobOrder}', [JobOrderController::class, 'destroy'])->middleware('can_do:joborders.delete');
        };
        // Users a job order can name as PIC. Only under job-orders: the old bundle never asks for it.
        Route::get('job-orders/pic-options', [JobOrderController::class, 'picOptions'])->middleware('can_do:joborders.manage');
        Route::prefix('job-orders')->group($jobOrderRoutes);
        Route::prefix('port-calls')->group($jobOrderRoutes);

        /* ── Invoices ─────────────────────────────────────────────────────── */
        Route::get('invoices/next-number', [InvoiceController::class, 'nextNumber']);
        Route::get('invoices/export', [ExportController::class, 'export']);
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::get('invoices/{invoice}/activities', [InvoiceActivityController::class, 'index']);
        Route::post('invoices', [InvoiceController::class, 'store'])->middleware('can_do:invoices.manage');
        Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->middleware('can_do:invoices.manage');
        Route::post('invoices/{invoice}/status', [InvoiceController::class, 'setStatus'])->middleware('can_do:invoices.manage');
        Route::post('invoices/{invoice}/convert-to-final', [InvoiceController::class, 'convertToFinal'])->middleware('can_do:invoices.manage');
        Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware('can_do:invoices.delete');

        /* ── Revenue & Profit report ──────────────────────────────────────── */
        Route::get('reports/revenue', [ReportController::class, 'revenue'])->middleware('can_do:reports.view');
        Route::get('reports/profit', [ReportController::class, 'profit'])->middleware('can_do:reports.view');

        /* ── PR Requests / Invoice Lines ──────────────────────────────────── */
        // Finance moves or updates lines
        Route::put('invoice-lines/{invoiceLine}', [InvoiceLineController::class, 'update'])->middleware('can_do:invoices.manage');

        // Attachments for invoice lines: every team attaches receipts; reading stays open.
        Route::post('invoice-lines/{invoiceLine}/attachments', [InvoiceLineAttachmentController::class, 'store'])->middleware('can_do:attachments.manage');
        Route::get('invoice-line-attachments/{attachment}/download', [InvoiceLineAttachmentController::class, 'downloadUrl']);
        Route::delete('invoice-line-attachments/{attachment}', [InvoiceLineAttachmentController::class, 'destroy'])->middleware('can_do:attachments.manage');

        /* ── Local vessel registry ────────────────────────────────────────── */
        Route::get('vessels', [AgencyVesselController::class, 'index']);
        Route::post('vessels', [AgencyVesselController::class, 'store'])->middleware('can_do:vessels.create');
        Route::put('vessels/{id}', [AgencyVesselController::class, 'update'])->middleware('can_do:vessels.manage');
        Route::delete('vessels/{id}', [AgencyVesselController::class, 'destroy'])->middleware('can_do:vessels.manage');

        /* ── Categories ───────────────────────────────────────────────────── */
        Route::get('invoice-line-categories', function () {
            return response()->json(['data' => InvoiceLineCategory::orderBy('name')->get()]);
        });
        Route::post('invoice-line-categories', function (Request $request) {
            $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name']);

            return response()->json(['data' => InvoiceLineCategory::create($data)], 201);
        })->middleware('can_do:categories.manage');
        Route::put('invoice-line-categories/{id}', function (Request $request, $id) {
            $cat = InvoiceLineCategory::findOrFail($id);
            $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name,'.$id]);
            $cat->update($data);

            return response()->json(['data' => $cat]);
        })->middleware('can_do:categories.manage');
        Route::delete('invoice-line-categories/{id}', function ($id) {
            $category = InvoiceLineCategory::findOrFail($id);

            // A hard delete: the FK would silently null the category on every line that
            // uses it (deleted lines included), so a category in use is refused instead.
            if (InvoiceLine::withTrashed()->where('category_id', $category->id)->exists()) {
                return response()->json([
                    'message' => 'This category is used by invoice lines; it cannot be deleted.',
                ], 422);
            }

            $category->delete();

            return response()->noContent();
        })->middleware('can_do:categories.manage');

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
