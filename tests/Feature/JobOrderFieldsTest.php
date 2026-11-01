<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class JobOrderFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function ops(): User
    {
        $user = User::factory()->create(['role' => 'Ops', 'is_active' => true]);
        Passport::actingAs($user);

        return $user;
    }

    /** @return array<string, mixed> the created job order as the API returns it */
    private function create(array $body = []): array
    {
        return $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV FIELDS '.Str::random(5), ...$body])
            ->assertCreated()->json('data');
    }

    public function test_a_new_job_order_takes_its_clients_default_currency(): void
    {
        $this->ops();
        $client = Client::create(['name' => 'SGD Principal', 'default_currency' => 'SGD']);

        $this->assertSame('SGD', $this->create(['ownerId' => $client->id, 'ownerName' => $client->name])['currency']);
        $this->assertSame('USD', $this->create()['currency']);
        $this->assertSame('IDR', $this->create(['ownerId' => $client->id, 'currency' => 'IDR'])['currency']);
    }

    public function test_the_master_draft_opens_in_the_job_orders_currency(): void
    {
        $this->ops();
        $id = $this->create(['currency' => 'SGD'])['id'];

        $this->assertSame('SGD', Invoice::where('job_order_id', $id)->value('currency'));
    }

    public function test_two_pics_are_stored_and_returned_by_name_only(): void
    {
        $this->ops();
        $marketing = User::factory()->create(['name' => 'Vina Marketing']);
        $operations = User::factory()->create(['name' => 'Fitri Ops']);

        $data = $this->create(['marketingPicId' => $marketing->id, 'opsPicId' => $operations->id]);

        $this->assertSame($marketing->id, $data['marketing_pic_id']);
        $this->assertSame(['id' => $marketing->id, 'name' => 'Vina Marketing'], $data['marketing_pic']);
        $this->assertSame(['id' => $operations->id, 'name' => 'Fitri Ops'], $data['ops_pic']);
    }

    public function test_a_pic_must_exist_and_a_malformed_id_is_a_422_not_a_500(): void
    {
        $this->ops();

        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV BAD PIC', 'marketingPicId' => 999999])
            ->assertUnprocessable()->assertJsonValidationErrors(['marketing_pic_id']);
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV BAD PIC', 'opsPicId' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ops_pic_id']);
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV BAD OWNER', 'ownerId' => 'not-a-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['owner_id']);
    }

    public function test_a_header_put_only_writes_what_it_sends(): void
    {
        $this->ops();
        $pic = User::factory()->create();
        $id = $this->create(['eta' => '2026-11-01', 'notes' => 'Keep me', 'marketingPicId' => $pic->id])['id'];

        $this->putJson("/api/v1/job-orders/{$id}", ['location' => 'Batu Ampar'])->assertOk();
        $this->assertDatabaseHas('job_orders', ['id' => $id, 'location' => 'Batu Ampar', 'notes' => 'Keep me', 'marketing_pic_id' => $pic->id]);
        $this->assertSame('2026-11-01', JobOrder::findOrFail($id)->eta->format('Y-m-d'));

        // An explicit null clears; what is not sent stays.
        $this->putJson("/api/v1/job-orders/{$id}", ['notes' => null, 'marketingPicId' => null])->assertOk();
        $this->assertDatabaseHas('job_orders', ['id' => $id, 'notes' => null, 'marketing_pic_id' => null, 'location' => 'Batu Ampar']);
    }

    public function test_the_old_free_text_pic_is_read_only(): void
    {
        $this->ops();
        $id = $this->create()['id'];
        DB::table('job_orders')->where('id', $id)->update(['pic_internal' => 'VINA']);

        $this->putJson("/api/v1/job-orders/{$id}", ['picInternal' => 'SOMEONE ELSE', 'location' => 'Nongsa'])->assertOk();

        $this->assertDatabaseHas('job_orders', ['id' => $id, 'pic_internal' => 'VINA', 'location' => 'Nongsa']);
    }

    public function test_the_currency_follows_while_only_the_empty_master_draft_exists(): void
    {
        $this->ops();
        $id = $this->create(['currency' => 'USD'])['id'];

        $this->putJson("/api/v1/job-orders/{$id}", ['currency' => 'SGD'])->assertOk()->assertJsonPath('data.currency', 'SGD');

        $this->assertSame('SGD', Invoice::where('job_order_id', $id)->value('currency'));
    }

    public function test_the_currency_is_fixed_once_an_invoice_has_lines(): void
    {
        $this->ops();
        $id = $this->create(['currency' => 'USD'])['id'];
        $draft = Invoice::where('job_order_id', $id)->firstOrFail();
        InvoiceLine::create(['invoice_id' => $draft->id, 'description' => 'Agency fee', 'amount' => 100]);

        $this->putJson("/api/v1/job-orders/{$id}", ['currency' => 'SGD'])
            ->assertUnprocessable()->assertJsonValidationErrors(['currency']);
        // Sending the currency it already has is not a change.
        $this->putJson("/api/v1/job-orders/{$id}", ['currency' => 'USD', 'location' => 'Sekupang'])->assertOk();
    }

    public function test_actual_departure_may_not_precede_actual_arrival(): void
    {
        $this->ops();
        $id = $this->create(['ata' => '2026-11-02T01:00:00Z'])['id'];

        $this->putJson("/api/v1/job-orders/{$id}", ['atd' => '2026-11-01T23:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors(['atd']);
        $this->putJson("/api/v1/job-orders/{$id}", ['atd' => '2026-11-03T08:30:00Z'])->assertOk();

        $row = $this->getJson('/api/v1/job-orders?status=enquiry')->json('data.0');
        $this->assertSame('2026-11-02T01:00:00.000000Z', $row['ata']);
        $this->assertSame('2026-11-03T08:30:00.000000Z', $row['atd']);
    }

    /** ATA/ATD are instants: an offset is converted to UTC, never stored as the wall time it names. */
    public function test_an_actual_time_sent_with_an_offset_is_stored_as_the_same_instant(): void
    {
        $this->ops();
        $id = $this->create(['ata' => '2026-11-02T08:00:00+07:00'])['id'];

        // 07:30 WIB is 00:30 UTC: before the 01:00 UTC arrival, whatever the wall clocks say.
        $this->putJson("/api/v1/job-orders/{$id}", ['atd' => '2026-11-02T07:30:00+07:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['atd']);
        $this->putJson("/api/v1/job-orders/{$id}", ['atd' => '2026-11-02T15:30:00+07:00'])->assertOk();

        $row = $this->getJson('/api/v1/job-orders?status=enquiry')->json('data.0');
        $this->assertSame('2026-11-02T01:00:00.000000Z', $row['ata']);
        $this->assertSame('2026-11-02T08:30:00.000000Z', $row['atd']);
    }

    public function test_pic_options_list_active_users_by_name_only(): void
    {
        $this->ops();
        User::factory()->create(['name' => 'Aa Active', 'is_active' => true]);
        $gone = User::factory()->create(['name' => 'Zz Gone', 'is_active' => false]);

        $options = collect($this->getJson('/api/v1/job-orders/pic-options?perPage=100')->assertOk()->json('data'));

        $this->assertContains('Aa Active', $options->pluck('name'));
        $this->assertNotContains('Zz Gone', $options->pluck('name'));
        $this->assertSame(['id', 'name'], array_keys($options->first()));

        // A saved PIC who has since been deactivated still gets a label.
        $this->getJson("/api/v1/job-orders/pic-options?ids[]={$gone->id}")->assertOk()->assertJsonPath('data.0.name', 'Zz Gone');
        // users.id is bigint: a malformed or out-of-range id matches nothing instead of failing the query on
        // PostgreSQL (tests/Integration/JobOrderFieldsPostgresTest proves it there; SQLite never fails).
        $this->getJson('/api/v1/job-orders/pic-options?ids[]=abc')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/job-orders/pic-options?ids[]=99999999999999999999')->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * The SPA puts the answer to a new follow-up into the detail dialog, which shows the PIC names and decides the
     * currency lock from the invoices: the answer carries what a board row carries.
     */
    public function test_a_new_follow_up_answers_with_the_job_order_as_the_board_lists_it(): void
    {
        $this->ops();
        $pic = User::factory()->create(['name' => 'Fitri Ops']);
        $id = $this->create(['opsPicId' => $pic->id])['id'];

        $data = $this->postJson("/api/v1/job-orders/{$id}/follow-ups", ['date' => '2026-10-29', 'note' => 'Called the agent'])
            ->assertCreated()->json('data');
        $row = $this->getJson('/api/v1/job-orders?status=enquiry')->assertOk()->json('data.0');

        $this->assertSame(['id' => $pic->id, 'name' => 'Fitri Ops'], $data['ops_pic']);
        $this->assertSame('Called the agent', $data['follow_ups'][0]['note']);
        $this->assertSame(0, $data['invoices'][0]['lines_count']); // the untouched master draft
        $this->assertEqualsCanonicalizing(array_keys($row), array_keys($data));
    }

    public function test_pic_options_are_only_for_the_people_who_edit_job_orders(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Finance', 'is_active' => true]));

        $this->getJson('/api/v1/job-orders/pic-options')->assertForbidden();
    }
}
