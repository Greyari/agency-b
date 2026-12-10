<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\AuditExport;
use App\Models\AuthSession;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\InvoicePayment;
use App\Models\JobOrder;
use App\Models\JobOrderCrew;
use App\Models\JobOrderItem;
use App\Models\JobOrderItemAttachment;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The acceptance matrix for access control: every protected API route × every role → 200-ish or 403, written out
 * by hand (not derived from config/permissions.php, which would only test the config against itself).
 *
 * "Allowed" means "the role gate lets the request through" — the controller may still answer 404/422 for the
 * dummy payload, which is not what is under test. "Denied" means exactly 403.
 *
 * A route that exists but is missing from the table fails test_every_protected_route_has_a_declared_rule, so a new
 * endpoint cannot ship without someone deciding who may call it.
 */
class RoleAccessMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['Admin', 'Ops', 'Finance', 'PR'];

    private const ADMIN = ['Admin'];

    private const OPS = ['Admin', 'Ops'];

    private const FINANCE = ['Admin', 'Finance'];

    /** [HTTP method, URI under /api/v1, roles allowed through] */
    private const RULES = [
        ['GET', 'dashboard', self::ALL],

        ['GET', 'clients', self::ALL],
        ['POST', 'clients', self::OPS],
        ['PUT', 'clients/{client}', self::OPS],
        ['DELETE', 'clients/{client}', self::ADMIN],

        ['GET', 'job-orders', self::ALL],
        ['GET', 'job-orders/pic-options', self::OPS],
        ['GET', 'job-orders/{jobOrder}', self::ALL],
        ['POST', 'job-orders', self::OPS],
        ['PUT', 'job-orders/{jobOrder}', self::OPS],
        ['POST', 'job-orders/{jobOrder}/status', self::OPS],
        ['POST', 'job-orders/{jobOrder}/follow-ups', self::OPS],
        ['GET', 'job-orders/{jobOrder}/billing-summary', self::ALL],
        ['DELETE', 'job-orders/{jobOrder}', self::ADMIN],

        // Job sheet (B5). Everyone reads it. Adding and removing items is jobitems.create (Ops, PR). The item PUT is open
        // to every role that holds either field group (all four do, by default); which KEYS a role may send is the
        // controller's rule (JobSheetAccessTest), not the route's.
        ['GET', 'job-orders/{jobOrder}/items', self::ALL],
        ['POST', 'job-orders/{jobOrder}/items', ['Admin', 'Ops', 'PR']],
        ['PUT', 'job-orders/{jobOrder}/items/reorder', ['Admin', 'Ops', 'PR']],
        ['GET', 'job-orders/{jobOrder}/crew', self::ALL],
        ['POST', 'job-orders/{jobOrder}/crew', ['Admin', 'Ops', 'PR']],
        ['PUT', 'job-order-crew/{crew}', ['Admin', 'Ops', 'PR']],
        ['DELETE', 'job-order-crew/{crew}', ['Admin', 'Ops', 'PR']],
        ['POST', 'job-orders/{jobOrder}/sync-billing-sheet', self::FINANCE],
        ['GET', 'job-orders/{jobOrder}/billing-diff', self::ALL],
        ['PUT', 'job-order-items/{jobOrderItem}', self::ALL],
        ['DELETE', 'job-order-items/{jobOrderItem}', ['Admin', 'Ops', 'PR']],
        ['POST', 'job-order-items/{jobOrderItem}/attachments', self::ALL],
        // The fixture's receipt has no uploader, so only costs.view (Admin, Finance) opens it: the controller's rule (D12).
        ['GET', 'job-order-item-attachments/{itemAttachment}/download', self::FINANCE],
        ['DELETE', 'job-order-item-attachments/{itemAttachment}', self::ALL],

        ['GET', 'invoices/export', self::ALL],
        ['GET', 'invoices', self::ALL],
        ['GET', 'invoices/{invoice}', self::ALL],
        ['GET', 'invoices/{invoice}/activities', self::ALL],
        ['GET', 'invoices/{invoice}/pdf', self::ALL],
        ['POST', 'invoices', self::FINANCE],
        ['PUT', 'invoices/{invoice}', self::FINANCE],
        ['DELETE', 'invoices/{invoice}', self::ADMIN],
        ['POST', 'invoices/{invoice}/issue', self::FINANCE],
        ['POST', 'invoices/{invoice}/mark-paid', self::FINANCE],
        ['POST', 'invoices/{invoice}/revise', self::FINANCE],
        ['GET', 'invoices/{invoice}/payments', self::ALL],
        ['POST', 'invoices/{invoice}/payments', self::FINANCE],
        ['DELETE', 'invoice-payments/{payment}', self::FINANCE],

        // Bank accounts and the company profile are printed on every invoice, so every role reads them; writing is settings.billing.
        ['GET', 'bank-accounts', self::ALL],
        ['POST', 'bank-accounts', self::ADMIN],
        ['PUT', 'bank-accounts/{bankAccount}', self::ADMIN],
        ['DELETE', 'bank-accounts/{bankAccount}', self::ADMIN],
        ['GET', 'settings/company-profile', self::ALL],
        ['PUT', 'settings/company-profile', self::ADMIN],

        ['GET', 'vessels', self::ALL],
        ['GET', 'vessels/{vessel}/history', self::ALL],
        ['POST', 'vessels', self::OPS],
        ['PUT', 'vessels/{vessel}', self::ADMIN],
        ['DELETE', 'vessels/{vessel}', self::ADMIN],

        ['GET', 'invoice-line-categories', self::ALL],
        ['POST', 'invoice-line-categories', self::ADMIN],
        ['PUT', 'invoice-line-categories/{category}', self::ADMIN],
        ['DELETE', 'invoice-line-categories/{category}', self::ADMIN],

        // Service catalog (B4): everyone reads it, Finance (catalog.manage) writes it.
        ['GET', 'service-items', self::ALL],
        ['POST', 'service-items', self::FINANCE],
        ['PUT', 'service-items/{item}', self::FINANCE],
        ['DELETE', 'service-items/{item}', self::FINANCE],
        ['GET', 'service-items/{item}/prices', self::ALL],
        ['POST', 'service-items/{item}/prices', self::FINANCE],
        ['GET', 'service-items/{item}/price-quote', self::ALL],
        ['PUT', 'service-item-prices/{price}', self::FINANCE],
        ['DELETE', 'service-item-prices/{price}', self::FINANCE],

        ['GET', 'quotation/preview', self::ALL],
        ['GET', 'quotation/pdf', self::ALL],

        ['GET', 'audit/logs', self::ADMIN],
        ['GET', 'audit/events', self::ADMIN],
        ['POST', 'audit/exports', self::ADMIN],
        ['GET', 'audit/exports/{export}', self::ADMIN],
        ['GET', 'audit/exports/{export}/download', self::ADMIN],
        ['GET', 'audit/settings', self::ADMIN],
        ['PUT', 'audit/settings', self::ADMIN],

        ['GET', 'admin/permissions', self::ADMIN],
        ['PUT', 'admin/permissions', self::ADMIN],

        ['GET', 'users', self::ADMIN],
        ['GET', 'users/export', self::ADMIN],
        ['GET', 'users/import/template', self::ADMIN],
        ['POST', 'users/import', self::ADMIN],
        ['POST', 'users/batch', self::ADMIN],
        ['POST', 'users', self::ADMIN],
        ['PUT', 'users/{user}', self::ADMIN],
        ['GET', 'users/{user}/sessions', self::ADMIN],
        ['DELETE', 'users/{user}/sessions', self::ADMIN],
        ['DELETE', 'users/{user}/sessions/{session}', self::ADMIN],

        // Own account: any signed-in role.
        ['GET', 'auth/me', self::ALL],
        ['PUT', 'auth/profile', self::ALL],
        ['POST', 'auth/change-password', self::ALL],
        ['POST', 'auth/logout', self::ALL],
        ['GET', 'auth/sessions', self::ALL],
        ['POST', 'auth/sessions/revoke-others', self::ALL],
        ['DELETE', 'auth/sessions/{session}', self::ALL],
    ];

    /** Routes that are meant to be reachable without a token. */
    private const PUBLIC = ['health', 'auth/login', 'auth/refresh', 'job-order-item-attachments/{itemAttachment}/file'];

    /** @return array<string, array{0: string, 1: string, 2: list<string>}> */
    public static function rules(): array
    {
        $cases = [];

        foreach (self::RULES as [$method, $uri, $roles]) {
            $cases["$method $uri"] = [$method, $uri, $roles];
        }

        return $cases;
    }

    public function test_every_protected_route_has_a_declared_rule(): void
    {
        $declared = collect(self::RULES)->map(fn ($r) => $r[0].' '.$r[1])->all();

        $actual = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/'))
            ->reject(fn ($route) => in_array(Str::after($route->uri(), 'api/v1/'), self::PUBLIC, true))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn ($m) => in_array($m, ['HEAD', 'OPTIONS'], true))
                ->map(fn ($m) => $m.' '.$this->normalise(Str::after($route->uri(), 'api/v1/')))
            )
            ->unique()
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing($declared, $actual, 'RULES and the real API routes have drifted apart');
    }

    /** @param  list<string>  $allowed */
    #[DataProvider('rules')]
    public function test_each_role_gets_exactly_the_access_the_matrix_declares(string $method, string $uri, array $allowed): void
    {
        foreach (self::ALL as $role) {
            $fx = $this->fixtures();
            Passport::actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));

            $status = $this->json($method, '/api/v1/'.$this->fill($uri, $fx))->getStatusCode();

            if (in_array($role, $allowed, true)) {
                $this->assertNotContains($status, [401, 403], "$role should pass the gate on $method $uri but got $status");
            } else {
                $this->assertSame(403, $status, "$role must be refused on $method $uri but got $status");
            }
        }
    }

    /** Same routes as rules(), without the roles: a provider wider than the test fails CI on PHPUnit 12.5. */
    public static function routes(): array
    {
        return array_map(fn (array $case) => [$case[0], $case[1]], self::rules());
    }

    #[DataProvider('routes')]
    public function test_no_token_no_entry(string $method, string $uri): void
    {
        $fx = $this->fixtures();

        $this->json($method, '/api/v1/'.$this->fill($uri, $fx))->assertUnauthorized();
    }

    /* ── helpers ────────────────────────────────────────────────────────────────── */

    /** The router names parameters after the model ({vessel}); the controllers for vessels and categories take {id}. */
    private function normalise(string $uri): string
    {
        return match (true) {
            str_starts_with($uri, 'vessels/{id}') => str_replace('{id}', '{vessel}', $uri),
            str_starts_with($uri, 'invoice-line-categories/{id}') => str_replace('{id}', '{category}', $uri),
            default => $uri,
        };
    }

    /** @return array<string, string> */
    private function fixtures(): array
    {
        $client = Client::create(['name' => 'Fx Client '.Str::random(8)]);
        $vessel = AgencyVessel::create(['name' => 'Fx Vessel '.Str::random(8)]);
        $call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => 'ongoing']);
        $crew = JobOrderCrew::create(['job_order_id' => $call->id, 'name' => 'Fx Crew']);
        $invoice = Invoice::create(['job_order_id' => $call->id, 'type' => 'pre_departure', 'status' => 'draft', 'currency' => 'USD']);
        $payment = InvoicePayment::create(['invoice_id' => $invoice->id, 'payment_date' => '2026-03-15', 'amount' => '10.00']);
        $category = InvoiceLineCategory::create(['name' => 'Fx Category '.Str::random(6)]);
        $item = ServiceItem::create(['category_id' => $category->id, 'code' => 'FX-'.Str::upper(Str::random(6)), 'name' => 'Fx Item', 'pricing_type' => 'fixed_unit']);
        $price = ServiceItemPrice::create(['service_item_id' => $item->id, 'currency' => 'USD', 'unit_price' => 10, 'valid_from' => '2026-01-01']);
        $jobOrderItem = JobOrderItem::create([
            'job_order_id' => $call->id, 'category_id' => $category->id, 'description' => 'Fx job sheet item', 'source' => 'by_request',
            'service_date' => '2026-03-10', 'qty' => 1, 'price_source' => 'manual',
        ]);
        $itemAttachment = JobOrderItemAttachment::create(['job_order_item_id' => $jobOrderItem->id, 'file_path' => 'fx/none.pdf', 'file_name' => 'none.pdf']);
        $bankAccount = BankAccount::create(['currency' => 'USD', 'bank_name' => 'Fx Bank', 'account_name' => 'Fx', 'account_number' => Str::random(8)]);
        $subject = User::factory()->create(['role' => 'Ops']);
        $session = AuthSession::create(['user_id' => $subject->id, 'access_token_id' => Str::random(40), 'last_active_at' => now()]);
        $export = AuditExport::create(['user_id' => $subject->id, 'format' => 'csv', 'scope' => 'activity', 'status' => 'queued']);

        return [
            '{client}' => $client->id,
            '{vessel}' => $vessel->id,
            '{jobOrder}' => $call->id,
            '{crew}' => $crew->id,
            '{invoice}' => $invoice->id,
            '{payment}' => $payment->id,
            '{category}' => $category->id,
            '{item}' => $item->id,
            '{price}' => $price->id,
            '{jobOrderItem}' => $jobOrderItem->id,
            '{itemAttachment}' => $itemAttachment->id,
            '{bankAccount}' => $bankAccount->id,
            '{user}' => (string) $subject->id,
            '{session}' => $session->id,
            '{export}' => $export->id,
        ];
    }

    /** @param  array<string, string>  $fx */
    private function fill(string $uri, array $fx): string
    {
        return strtr($uri, $fx);
    }
}
