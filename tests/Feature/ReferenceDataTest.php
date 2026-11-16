<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Vessels and line categories are reference data that transactions point at: one in
 * use cannot be deleted, and a vessel rename follows into the job orders' name snapshot.
 */
class ReferenceDataTest extends TestCase
{
    use RefreshDatabase;

    private AgencyVessel $vessel;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Admin']));
        $this->vessel = AgencyVessel::create(['name' => 'MV TAHA ASSAFA']);
    }

    private function callFor(AgencyVessel $vessel): JobOrder
    {
        return JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => 'departed']);
    }

    public function test_a_vessel_with_job_orders_cannot_be_deleted(): void
    {
        $this->callFor($this->vessel)->delete(); // even a deleted call still points at it

        $this->deleteJson("/api/v1/vessels/{$this->vessel->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'job orders'));

        $this->assertNotSoftDeleted($this->vessel);
    }

    public function test_an_unused_vessel_can_be_deleted(): void
    {
        $this->deleteJson("/api/v1/vessels/{$this->vessel->id}")->assertNoContent();

        $this->assertSoftDeleted($this->vessel);
    }

    public function test_renaming_a_vessel_updates_its_job_orders(): void
    {
        $call = $this->callFor($this->vessel);
        $gone = $this->callFor($this->vessel);
        $gone->delete();

        $this->putJson("/api/v1/vessels/{$this->vessel->id}", ['name' => 'MV TAHA ASSAFA II'])->assertOk();

        $this->assertSame('MV TAHA ASSAFA II', $call->fresh()->vessel_name);
        $this->assertSame('MV TAHA ASSAFA II', JobOrder::withTrashed()->find($gone->id)->vessel_name);
    }

    public function test_a_category_used_by_an_invoice_line_cannot_be_deleted(): void
    {
        $category = InvoiceLineCategory::create(['name' => 'Agency Fee']);
        $invoice = Invoice::create(['job_order_id' => $this->callFor($this->vessel)->id, 'type' => 'additional', 'status' => 'void', 'currency' => 'USD']);
        $line = $invoice->lines()->create(['description' => 'Agency fee', 'amount' => 100, 'category_id' => $category->id]); // a void version still uses it

        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'invoice lines'));

        $this->assertModelExists($category);
        $this->assertSame($category->id, $line->fresh()->category_id);
    }

    public function test_a_category_used_by_a_catalog_item_cannot_be_deleted(): void
    {
        $category = InvoiceLineCategory::create(['name' => 'Catalog Visa']);
        $item = ServiceItem::create(['category_id' => $category->id, 'code' => 'VISA-1', 'name' => 'Visa on arrival', 'pricing_type' => 'ad_hoc']);

        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This category is used by the service catalog; it cannot be deleted.');

        $this->assertModelExists($category);
        $this->assertSame($category->id, $item->fresh()->category_id);

        // Once the item is gone the category can go.
        $item->delete();
        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")->assertNoContent();
    }

    public function test_an_unused_category_is_deleted_permanently(): void
    {
        $category = InvoiceLineCategory::create(['name' => 'Visa']);

        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")->assertNoContent();

        $this->assertModelMissing($category);
    }

    public function test_a_malformed_category_id_is_a_404_before_it_reaches_the_database(): void
    {
        $category = InvoiceLineCategory::create(['name' => 'Visa']);

        $this->putJson('/api/v1/invoice-line-categories/abc', ['name' => 'Renamed'])->assertNotFound();
        $this->deleteJson('/api/v1/invoice-line-categories/abc')->assertNotFound();

        // On SQLite `findOrFail('abc')` is a 404 as well, so the answer alone cannot tell the route constraint from the
        // lookup; PostgreSQL fails the lookup with 22P02 (a 500). So the router itself must refuse to match the path.
        foreach (['PUT', 'DELETE'] as $method) {
            try {
                Route::getRoutes()->match(Request::create('/api/v1/invoice-line-categories/abc', $method));
                $this->fail("{$method} /invoice-line-categories/abc reached a controller: the route has no uuid constraint.");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }

            // The same route still takes a real id.
            $this->assertNotNull(Route::getRoutes()->match(Request::create("/api/v1/invoice-line-categories/{$category->id}", $method)));
        }
    }

    public function test_ops_can_add_a_vessel(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));

        $this->postJson('/api/v1/vessels', ['name' => 'TB 1000-07'])->assertCreated();
    }
}
