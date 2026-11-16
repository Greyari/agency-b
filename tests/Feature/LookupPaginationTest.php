<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\JobOrder;
use App\Models\User;
use Database\Seeders\E2eFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Dropdowns over big tables: clients and job orders must be searchable and pageable on the server, the
 * selected value must be resolvable by id, and callers that send no paging parameters keep the old shape.
 */
class LookupPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Passport::actingAs(User::factory()->create(['role' => 'PR']));
    }

    public function test_clients_without_paging_params_keep_the_unpaginated_shape(): void
    {
        Client::create(['name' => 'Alpha Marine']);
        Client::create(['name' => 'Beta Lines']);

        $res = $this->getJson('/api/v1/clients')->assertOk();

        $res->assertJsonCount(2, 'data');
        $this->assertArrayNotHasKey('current_page', $res->json());
    }

    public function test_clients_page_by_page_with_a_total(): void
    {
        (new E2eFixtureSeeder)->withCounts(45, 0, 0)->run();

        $first = $this->getJson('/api/v1/clients?perPage=20&page=1')->assertOk();
        $first->assertJsonPath('per_page', 20)->assertJsonPath('total', 45)->assertJsonPath('last_page', 3);
        $this->assertCount(20, $first->json('data'));

        $third = $this->getJson('/api/v1/clients?perPage=20&page=3')->assertOk();
        $this->assertCount(5, $third->json('data'));

        // Stable order across pages: no row appears twice.
        $second = $this->getJson('/api/v1/clients?perPage=20&page=2')->json('data');
        $ids = array_merge(array_column($first->json('data'), 'id'), array_column($second, 'id'), array_column($third->json('data'), 'id'));
        $this->assertCount(45, array_unique($ids));
    }

    public function test_per_page_is_capped_and_the_snake_case_alias_works(): void
    {
        (new E2eFixtureSeeder)->withCounts(130, 0, 0)->run();

        $this->assertCount(100, $this->getJson('/api/v1/clients?perPage=5000')->assertOk()->json('data'));
        $this->assertCount(7, $this->getJson('/api/v1/clients?per_page=7')->assertOk()->json('data'));
        // Garbage falls back to a sane default instead of a 500.
        $this->getJson('/api/v1/clients?perPage=abc')->assertOk();
        $this->getJson('/api/v1/clients?perPage=-3')->assertOk();
    }

    public function test_clients_search_filters_server_side_and_is_case_insensitive(): void
    {
        Client::create(['name' => 'Samudera Indonesia']);
        Client::create(['name' => 'Pacific Star', 'legal_name' => 'PT Samudera Raya']);
        Client::create(['name' => 'Orient Lines']);

        $names = array_column($this->getJson('/api/v1/clients?perPage=20&search=SAMUDERA')->assertOk()->json('data'), 'name');

        $this->assertEqualsCanonicalizing(['Samudera Indonesia', 'Pacific Star'], $names);
    }

    public function test_clients_ids_resolves_the_selected_rows_even_when_inactive(): void
    {
        $active = Client::create(['name' => 'Active One', 'is_active' => true]);
        $inactive = Client::create(['name' => 'Inactive One', 'is_active' => false]);
        Client::create(['name' => 'Bystander']);

        $res = $this->getJson('/api/v1/clients?activeOnly=1&perPage=20&ids[]='.$inactive->id.'&ids[]='.$active->id)->assertOk();

        $this->assertEqualsCanonicalizing(['Active One', 'Inactive One'], array_column($res->json('data'), 'name'));
    }

    public function test_active_only_hides_inactive_clients_from_a_plain_search(): void
    {
        Client::create(['name' => 'Gamma Active', 'is_active' => true]);
        Client::create(['name' => 'Gamma Inactive', 'is_active' => false]);

        $names = array_column($this->getJson('/api/v1/clients?activeOnly=1&perPage=20&search=gamma')->json('data'), 'name');

        $this->assertSame(['Gamma Active'], $names);
    }

    public function test_job_orders_accept_a_comma_separated_status_list(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV TEST']);
        foreach (['enquiry', 'ongoing', 'departed', 'lost'] as $status) {
            JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV '.$status, 'status' => $status]);
        }

        $names = array_column($this->getJson('/api/v1/job-orders?status=ongoing,departed&perPage=50')->assertOk()->json('data'), 'vessel_name');
        $this->assertEqualsCanonicalizing(['MV ongoing', 'MV departed'], $names);

        // The single-status form the board uses keeps working.
        $this->assertCount(1, $this->getJson('/api/v1/job-orders?status=enquiry')->json('data'));
        // Unknown statuses match nothing rather than everything.
        $this->assertCount(0, $this->getJson('/api/v1/job-orders?status=bogus')->json('data'));
    }

    public function test_job_orders_compact_mode_skips_the_heavy_relations(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV LIGHT']);
        JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV LIGHT', 'status' => 'ongoing']);

        $row = $this->getJson('/api/v1/job-orders?compact=1&perPage=10')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('follow_ups', $row);
        $this->assertArrayNotHasKey('billing_status', $row);

        $full = $this->getJson('/api/v1/job-orders?perPage=10')->assertOk()->json('data.0');
        $this->assertArrayHasKey('follow_ups', $full);
        $this->assertArrayHasKey('billing_status', $full);
    }

    public function test_job_orders_ids_resolve_a_selected_call_regardless_of_status(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV PICKED']);
        $picked = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV PICKED', 'status' => 'lost']);
        JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV OTHER', 'status' => 'ongoing']);

        $res = $this->getJson('/api/v1/job-orders?compact=1&ids[]='.$picked->id)->assertOk();

        $this->assertSame(['MV PICKED'], array_column($res->json('data'), 'vessel_name'));
    }

    public function test_job_order_search_matches_vessel_or_client_name(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV X']);
        JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV NEPTUNE', 'owner_name' => 'Acme', 'status' => 'ongoing']);
        JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV OTHER', 'owner_name' => 'Neptune Lines', 'status' => 'ongoing']);
        JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV UNRELATED', 'owner_name' => 'Zed', 'status' => 'ongoing']);

        $names = array_column($this->getJson('/api/v1/job-orders?compact=1&search=neptune')->json('data'), 'vessel_name');

        $this->assertEqualsCanonicalizing(['MV NEPTUNE', 'MV OTHER'], $names);
    }
}
