<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\JobOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `agency:merge-clients` folds duplicate client rows into one survivor. It is
 * purely local — Agency owns its clients outright.
 */
class MergeClientsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function jobOrderFor(Client $client, string $vesselName = 'MV Test'): JobOrder
    {
        $vessel = AgencyVessel::create(['name' => $vesselName]);

        return JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vesselName,
            'owner_id' => $client->id,
            'owner_name' => $client->name,
        ]);
    }

    public function test_it_repoints_job_orders_and_soft_deletes_the_duplicates(): void
    {
        $survivor = Client::create(['name' => 'PT. Boskalis Indonesia']);
        $duplicate = Client::create(['name' => 'Boskalis Indonesia PT']);

        $call = $this->jobOrderFor($duplicate, 'MV Ndeavor');

        $this->artisan('agency:merge-clients', [
            'survivor' => $survivor->id,
            'merged' => [$duplicate->id],
        ])->assertSuccessful();

        $call->refresh();
        $this->assertSame($survivor->id, $call->owner_id);
        // The denormalised snapshot must follow, or lists and invoices keep
        // showing the merged-away spelling.
        $this->assertSame('PT. Boskalis Indonesia', $call->owner_name);

        $this->assertSoftDeleted('clients', ['id' => $duplicate->id]);
        $this->assertDatabaseHas('clients', ['id' => $survivor->id, 'deleted_at' => null]);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $survivor = Client::create(['name' => 'DEME Singapore']);
        $duplicate = Client::create(['name' => 'DEME S.G.']);
        $call = $this->jobOrderFor($duplicate, 'MV Bonny River');

        $this->artisan('agency:merge-clients', [
            'survivor' => $survivor->id,
            'merged' => [$duplicate->id],
            '--dry-run' => true,
        ])->assertSuccessful();

        $call->refresh();
        $this->assertSame($duplicate->id, $call->owner_id);
        $this->assertDatabaseHas('clients', ['id' => $duplicate->id, 'deleted_at' => null]);
    }

    public function test_it_refuses_a_partial_merge_when_an_id_is_unknown(): void
    {
        $survivor = Client::create(['name' => 'Jurong Port']);
        $duplicate = Client::create(['name' => 'Jurong Port Pte']);
        $call = $this->jobOrderFor($duplicate, 'MV Rotterdam');

        $this->artisan('agency:merge-clients', [
            'survivor' => $survivor->id,
            'merged' => [$duplicate->id, '00000000-0000-7000-8000-000000000000'],
        ])->assertFailed();

        // Nothing may be written when one id is bogus — a half-done merge is
        // worse than none, because the operator believes it finished.
        $call->refresh();
        $this->assertSame($duplicate->id, $call->owner_id);
        $this->assertDatabaseHas('clients', ['id' => $duplicate->id, 'deleted_at' => null]);
    }
}
