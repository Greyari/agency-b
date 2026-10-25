<?php

use App\Http\Controllers\Api\AgencyVesselController;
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
use App\Http\Controllers\Api\PortCallController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\UserController;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agency API v1  (all prefixed with /api/v1)
|--------------------------------------------------------------------------
| Self-contained (owner decision 2026-07-15): no Master Data in the request
| path — clients live in the local `clients` table. Two teams:
|   · Ops     (Admin+Ops)     — port-call board, follow-ups, clients, vessels
|   · Finance (Admin+Finance) — invoices
| Every authenticated role can READ everything (Finance sees the board to know
| what to invoice; Ops sees invoice status). WRITES are gated per team below.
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

        Route::middleware('auth:api')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::post('change-password', [AuthController::class, 'changePassword']);
        });
    });

    Route::middleware('auth:api')->group(function () {

        $admin = 'role:Admin';
        $ops = 'role:Admin,Ops';
        $finance = 'role:Admin,Finance';

        Route::get('dashboard', [DashboardController::class, 'index']);
        Route::get('dashboard/executive', [ExecutiveDashboardController::class, 'index'])->middleware($finance);

        /* ── Clients (local; Ops writes) ──────────────────────────────────── */
        Route::get('clients', [ClientController::class, 'index']);
        Route::post('clients', [ClientController::class, 'store'])->middleware($ops);
        Route::put('clients/{client}', [ClientController::class, 'update'])->middleware($ops);
        Route::delete('clients/{client}', [ClientController::class, 'destroy'])->middleware($admin);

        /* ── Port calls (Ops writes) ──────────────────────────────────────── */
        Route::get('port-calls', [PortCallController::class, 'index']);
        Route::post('port-calls', [PortCallController::class, 'store'])->middleware($ops);
        Route::put('port-calls/{portCall}', [PortCallController::class, 'update'])->middleware($ops);
        Route::post('port-calls/{portCall}/status', [PortCallController::class, 'setStatus'])->middleware($ops);
        Route::post('port-calls/{portCall}/follow-ups', [PortCallController::class, 'addFollowUp'])->middleware($ops);
        Route::delete('port-calls/{portCall}', [PortCallController::class, 'destroy'])->middleware($admin);

        /* ── Invoices (Finance writes) ────────────────────────────────────── */
        Route::get('invoices/next-number', [InvoiceController::class, 'nextNumber']);
        Route::get('invoices/export', [ExportController::class, 'export']);
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::get('invoices/{invoice}/activities', [InvoiceActivityController::class, 'index']);
        Route::post('invoices', [InvoiceController::class, 'store'])->middleware($finance);
        Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->middleware($finance);
        Route::post('invoices/{invoice}/status', [InvoiceController::class, 'setStatus'])->middleware($finance);
        Route::post('invoices/{invoice}/convert-to-final', [InvoiceController::class, 'convertToFinal'])->middleware($finance);
        Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware($admin);

        /* ── Revenue & Profit report (Finance) ────────────────────────────── */
        Route::get('reports/revenue', [ReportController::class, 'revenue'])->middleware($finance);
        Route::get('reports/profit', [ReportController::class, 'profit'])->middleware($finance);

        /* ── PR Requests / Invoice Lines ──────────────────────────────────── */
        // PR (and Ops, who also raise them) writes requests onto the port call's draft.
        Route::post('port-calls/{portCall}/requests', [InvoiceLineController::class, 'storeRequest'])->middleware('role:Admin,Ops,PR');

        // Finance moves or updates lines
        Route::put('invoice-lines/{invoiceLine}', [InvoiceLineController::class, 'update'])->middleware($finance);

        // Attachments for invoice lines: every team attaches receipts; reading stays open.
        $attachments = 'role:Admin,Ops,Finance,PR';
        Route::post('invoice-lines/{invoiceLine}/attachments', [InvoiceLineAttachmentController::class, 'store'])->middleware($attachments);
        Route::get('invoice-line-attachments/{attachment}/download', [InvoiceLineAttachmentController::class, 'downloadUrl']);
        Route::delete('invoice-line-attachments/{attachment}', [InvoiceLineAttachmentController::class, 'destroy'])->middleware($attachments);

        /* ── Local vessel registry (Ops writes) ───────────────────────────── */
        Route::get('vessels', [AgencyVesselController::class, 'index']);
        Route::post('vessels', [AgencyVesselController::class, 'store'])->middleware($ops);
        Route::put('vessels/{id}', [AgencyVesselController::class, 'update'])->middleware($admin);
        Route::delete('vessels/{id}', [AgencyVesselController::class, 'destroy'])->middleware($admin);

        /* ── Categories (Admin writes) ────────────────────────────────────── */
        Route::get('invoice-line-categories', function () {
            return response()->json(['data' => InvoiceLineCategory::orderBy('name')->get()]);
        });
        Route::post('invoice-line-categories', function (Request $request) {
            $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name']);

            return response()->json(['data' => InvoiceLineCategory::create($data)], 201);
        })->middleware($admin);
        Route::put('invoice-line-categories/{id}', function (Request $request, $id) {
            $cat = InvoiceLineCategory::findOrFail($id);
            $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name,'.$id]);
            $cat->update($data);

            return response()->json(['data' => $cat]);
        })->middleware($admin);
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
        })->middleware($admin);

        /* ── Operator accounts (Admin) ────────────────────────────────────── */
        Route::get('users', [UserController::class, 'index'])->middleware($admin);
        Route::post('users', [UserController::class, 'store'])->middleware($admin);
        Route::put('users/{user}', [UserController::class, 'update'])->middleware($admin);
    });
});
