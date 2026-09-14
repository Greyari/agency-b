<?php

use App\Http\Controllers\Api\AgencyVesselController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PortCallController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\UserController;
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

Route::prefix('v1')->group(function () {

    // Deploy gate and uptime probe: proves the database answers and names the build that
    // answered. Public on purpose — see HealthController.
    Route::get('health', HealthController::class)->middleware('throttle:60,1');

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
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::post('invoices', [InvoiceController::class, 'store'])->middleware($finance);
        Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->middleware($finance);
        Route::post('invoices/{invoice}/status', [InvoiceController::class, 'setStatus'])->middleware($finance);
        Route::post('invoices/{invoice}/convert-to-final', [InvoiceController::class, 'convertToFinal'])->middleware($finance);
        Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware($admin);

        /* ── Revenue report (Finance) ─────────────────────────────────────── */
        Route::get('reports/revenue', [ReportController::class, 'revenue'])->middleware($finance);

        /* ── Local vessel registry (Ops writes) ───────────────────────────── */
        Route::get('vessels', [AgencyVesselController::class, 'index']);
        Route::post('vessels', [AgencyVesselController::class, 'store'])->middleware($ops);
        Route::put('vessels/{id}', [AgencyVesselController::class, 'update'])->middleware($admin);
        Route::delete('vessels/{id}', [AgencyVesselController::class, 'destroy'])->middleware($admin);

        /* ── Operator accounts (Admin) ────────────────────────────────────── */
        Route::get('users', [UserController::class, 'index'])->middleware($admin);
        Route::post('users', [UserController::class, 'store'])->middleware($admin);
        Route::put('users/{user}', [UserController::class, 'update'])->middleware($admin);
    });
});
