<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\User;
use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsJobSheet;
use Tests\TestCase;

/**
 * Who may send which key to a job-sheet item, who sees cost and fee, and who may open the receipt behind a cost.
 *
 * Defaults: Ops and PR hold jobitems.create (the work fields), Finance holds jobitems.price (the price fields), Admin
 * holds both; costs.view is Finance and Admin. The saved matrix can regrant any of it.
 */
final class JobSheetAccessTest extends TestCase
{
    use BuildsJobSheet;
    use RefreshDatabase;

    private JobOrder $jobOrder;

    /** A cost-plus item with a distinctive cost and fee, so a leak is found by value as well as by key. */
    private JobOrderItem $row;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.attachments' => 'local']);
        Storage::fake('local');

        $this->jobOrder = $this->jobOrderFor($this->client('Acme Shipping'));
        $this->row = $this->itemRow($this->jobOrder, [
            'service_item_id' => $this->costPlusItem()->id,
            'description' => 'Hotel',
            'cost' => '73.21',
            'fee_pct' => '13.37',
            'billing_amount' => '83.00',
            'price_source' => 'client_price',
        ]);
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool}> role, may change work fields, may change price fields */
    public static function roles(): array
    {
        return [
            'Admin' => ['Admin', true, true],
            'Ops' => ['Ops', true, false],
            'PR' => ['PR', true, false],
            'Finance' => ['Finance', false, true],
        ];
    }

    /* ── D3: the two field groups ───────────────────────────────────────────── */

    #[DataProvider('roles')]
    public function test_each_role_may_send_exactly_the_groups_it_holds(string $role, bool $work, bool $price): void
    {
        $this->actAs($role);
        $url = "/api/v1/job-order-items/{$this->row->id}";

        $workResponse = $this->putJson($url, ['description' => 'Changed by '.$role]);
        $priceResponse = $this->putJson($url, ['cost' => '80.00']);
        $bothResponse = $this->putJson($url, ['qty' => 2, 'cost' => '90.00']);

        $work ? $workResponse->assertOk() : $workResponse->assertForbidden();
        $price ? $priceResponse->assertOk() : $priceResponse->assertForbidden();
        ($work && $price) ? $bothResponse->assertOk() : $bothResponse->assertForbidden();

        $row = JobOrderItem::findOrFail($this->row->id);
        $this->assertSame($work ? 'Changed by '.$role : 'Hotel', $row->description);
        $this->assertSame(($work && $price) ? '90.00' : ($price ? '80.00' : '73.21'), $row->cost);
        $this->assertSame(($work && $price) ? '2.000' : '1.000', $row->qty);
    }

    public function test_a_refused_group_names_itself_and_nothing_is_saved(): void
    {
        $this->actAs('Ops');
        $response = $this->putJson("/api/v1/job-order-items/{$this->row->id}", ['description' => 'Allowed', 'cost' => '1.00'])->assertForbidden();

        $this->assertStringContainsString('price', $response->json('message'));
        $this->assertStringNotContainsString('work', $response->json('message'));
        $this->assertSame('Hotel', JobOrderItem::findOrFail($this->row->id)->description, 'the allowed key is not applied either');

        $this->actAs('Finance');
        $response = $this->putJson("/api/v1/job-order-items/{$this->row->id}", ['description' => 'Nope'])->assertForbidden();
        $this->assertStringContainsString('work', $response->json('message'));
        $this->assertStringNotContainsString('price', $response->json('message'));
    }

    public function test_every_price_key_belongs_to_the_price_group_even_when_null(): void
    {
        $this->actAs('Ops');

        foreach (['unitPrice', 'cost', 'feePct', 'billingAmount', 'priceOverrideReason'] as $key) {
            $this->putJson("/api/v1/job-order-items/{$this->row->id}", [$key => null])->assertForbidden();
        }
    }

    public function test_every_work_key_belongs_to_the_work_group(): void
    {
        $this->actAs('Finance');

        foreach (['description' => 'x', 'categoryId' => $this->category()->id, 'source' => 'contract', 'serviceDate' => '2026-04-01', 'qty' => 2] as $key => $value) {
            $this->putJson("/api/v1/job-order-items/{$this->row->id}", [$key => $value])->assertForbidden();
        }
    }

    public function test_a_role_with_neither_group_is_refused_even_with_an_empty_body(): void
    {
        $this->actAs('Ops');
        $registry = app(PermissionRegistry::class);
        $matrix = $registry->matrix();
        $matrix['jobitems.create'] = array_values(array_diff($matrix['jobitems.create'], ['Ops']));
        $registry->update($matrix, 'test');

        $this->putJson("/api/v1/job-order-items/{$this->row->id}", [])->assertForbidden();
        $this->deleteJson("/api/v1/job-order-items/{$this->row->id}")->assertForbidden();
        $this->postItem($this->jobOrder, $this->freeForm())->assertForbidden();
    }

    public function test_adding_an_item_with_a_price_key_needs_the_price_group_too(): void
    {
        foreach (['Ops', 'PR'] as $role) {
            $this->actAs($role);

            $this->postItem($this->jobOrder, $this->freeForm(['billingAmount' => '10.00']))->assertForbidden();
            $this->postItem($this->jobOrder, $this->freeForm(['cost' => '10.00']))->assertForbidden();
            $this->postItem($this->jobOrder, $this->freeForm())->assertCreated();
        }

        $this->assertSame(1 + 2, JobOrderItem::count());

        $this->actAs('Admin');
        $this->postItem($this->jobOrder, $this->freeForm(['billingAmount' => '10.00']))->assertCreated();
    }

    public function test_finance_cannot_add_or_remove_items(): void
    {
        $this->actAs('Finance');

        $this->postItem($this->jobOrder, $this->freeForm())->assertForbidden();
        $this->deleteJson("/api/v1/job-order-items/{$this->row->id}")->assertForbidden();
        $this->assertModelExists($this->row);
    }

    public function test_ops_and_pr_remove_items_and_the_audit_row_names_them(): void
    {
        foreach (['Ops', 'PR'] as $role) {
            $user = $this->actAs($role);
            $row = $this->itemRow($this->jobOrder);

            $this->deleteJson("/api/v1/job-order-items/{$row->id}")->assertNoContent();

            $this->assertSame($user->id, Activity::where('subject_id', $row->id)->where('event', 'deleted')->firstOrFail()->causer_id);
        }
    }

    /* ── K-01: cost and fee are for costs.view ─────────────────────────────── */

    private function assertShowsNoCost(TestResponse $response, string $path): void
    {
        $response->assertJsonMissingPath($path.'.cost')->assertJsonMissingPath($path.'.fee_pct');
        $this->assertStringNotContainsString('73.21', $response->getContent());
        $this->assertStringNotContainsString('13.37', $response->getContent());
    }

    public function test_ops_and_pr_never_receive_cost_or_fee(): void
    {
        foreach (['Ops', 'PR'] as $role) {
            $this->actAs($role);

            $list = $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk();
            $this->assertShowsNoCost($list, 'data.0');
            $list->assertJsonMissingPath('meta.cost_total')->assertJsonPath('meta.billing_total', '83.00');
            // The amount to bill is theirs to see; so is the status of the cost.
            $list->assertJsonPath('data.0.billing_amount', '83.00')->assertJsonPath('data.0.pricing_status', 'ready');

            $this->assertShowsNoCost($this->putJson("/api/v1/job-order-items/{$this->row->id}", ['description' => 'Edited by '.$role])->assertOk(), 'data');

            // A cost-plus item added by them: the fee is stored from the quote and still not shown.
            $item = $this->costPlusItem(['default_fee_pct' => '13.37']);
            $created = $this->postItem($this->jobOrder, $this->fromCatalog($item))->assertCreated();
            $this->assertShowsNoCost($created, 'data');
            $created->assertJsonPath('data.pricing_status', 'awaiting_cost');
            $this->assertSame('13.37', JobOrderItem::findOrFail($created->json('data.id'))->fee_pct);
        }
    }

    public function test_finance_and_admin_receive_cost_fee_and_the_cost_total(): void
    {
        foreach (['Finance', 'Admin'] as $role) {
            $this->actAs($role);

            $list = $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk();
            $list->assertJsonPath('data.0.cost', '73.21')->assertJsonPath('data.0.fee_pct', '13.37')->assertJsonPath('meta.cost_total', '73.21');

            $this->putJson("/api/v1/job-order-items/{$this->row->id}", ['cost' => '73.21'])
                ->assertOk()->assertJsonPath('data.cost', '73.21')->assertJsonPath('data.fee_pct', '13.37');
        }
    }

    public function test_costs_view_alone_decides_who_sees_cost_not_the_price_group(): void
    {
        $registry = app(PermissionRegistry::class);
        $matrix = $registry->matrix();
        $matrix['costs.view'] = ['Admin', 'Ops'];      // Ops sees costs ...
        $matrix['jobitems.price'] = ['Admin'];          // ... and Finance prices nothing, yet is not shown them
        $registry->update($matrix, 'test');

        $this->actAs('Ops');
        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('data.0.cost', '73.21')->assertJsonPath('meta.cost_total', '73.21');

        $this->actAs('Finance');
        $this->assertShowsNoCost($this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk(), 'data.0');
        $this->putJson("/api/v1/job-order-items/{$this->row->id}", ['cost' => '1.00'])->assertForbidden();
    }

    /* ── D12: the receipt behind a cost ────────────────────────────────────── */

    private function upload(string $role): string
    {
        $this->actAs($role);

        return $this->postJson("/api/v1/job-order-items/{$this->row->id}/attachments", [
            'file' => UploadedFile::fake()->create('vendor-invoice.pdf', 10, 'application/pdf'),
        ])->assertCreated()->json('data.id');
    }

    public function test_anyone_with_attachments_manage_uploads_and_deletes(): void
    {
        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            $id = $this->upload($role);

            $this->deleteJson("/api/v1/job-order-item-attachments/{$id}")->assertNoContent();
        }
    }

    public function test_only_costs_view_or_the_uploader_may_open_a_receipt(): void
    {
        $id = $this->upload('Ops');
        $uploader = User::findOrFail(JobOrderItem::findOrFail($this->row->id)->attachments()->findOrFail($id)->uploaded_by);
        $download = "/api/v1/job-order-item-attachments/{$id}/download";

        // The uploader opens their own receipt; a colleague with the same role does not.
        Passport::actingAs($uploader);
        $this->getJson($download)->assertOk()->assertJsonStructure(['url']);

        foreach (['Ops', 'PR'] as $role) {
            $this->actAs($role);
            $this->getJson($download)->assertForbidden();
        }
        foreach (['Finance', 'Admin'] as $role) {
            $this->actAs($role);
            $this->getJson($download)->assertOk()->assertJsonStructure(['url']);
        }
    }

    public function test_a_refused_download_leaves_no_download_row_and_a_granted_one_does(): void
    {
        $id = $this->upload('Ops');
        $this->actAs('PR');
        $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->assertForbidden();
        $this->assertSame(0, Activity::where('event', 'attachment.downloaded')->count());

        $finance = $this->actAs('Finance');
        $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->assertOk();
        $this->assertSame($finance->id, Activity::where('event', 'attachment.downloaded')->sole()->causer_id);
    }

    public function test_the_list_names_the_files_to_everyone(): void
    {
        $this->upload('Ops');

        foreach (['Ops', 'PR', 'Finance', 'Admin'] as $role) {
            $this->actAs($role);

            $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")
                ->assertOk()->assertJsonPath('data.0.attachments.0.file_name', 'vendor-invoice.pdf');
        }
    }

    /* ── can_download: the same rule as the download endpoint, told to the SPA so it can hide a dead button ── */

    private function canDownloadFor(string $role): bool
    {
        $this->actAs($role);

        return $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->json('data.0.attachments.0.can_download');
    }

    public function test_the_list_tells_each_caller_whether_they_may_open_a_file(): void
    {
        $this->upload('Ops');

        $this->assertFalse($this->canDownloadFor('Ops'), 'another Ops user than the uploader');
        $this->assertFalse($this->canDownloadFor('PR'));
        $this->assertTrue($this->canDownloadFor('Finance'));
        $this->assertTrue($this->canDownloadFor('Admin'));
    }

    public function test_the_uploader_may_open_their_own_file(): void
    {
        $id = $this->upload('Ops');
        $uploader = User::findOrFail(JobOrderItem::findOrFail($this->row->id)->attachments()->findOrFail($id)->uploaded_by);
        Passport::actingAs($uploader);

        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('data.0.attachments.0.can_download', true);
    }

    public function test_a_file_without_a_known_uploader_opens_for_costs_view_only(): void
    {
        $this->row->attachments()->create(['file_path' => 'attachments/old.pdf', 'file_name' => 'old.pdf', 'uploaded_by' => null]);

        $this->assertFalse($this->canDownloadFor('Ops'));
        $this->assertTrue($this->canDownloadFor('Finance'));
    }

    public function test_the_item_answers_of_a_put_carry_the_flag_too(): void
    {
        $id = $this->upload('Ops');
        $uploader = User::findOrFail(JobOrderItem::findOrFail($this->row->id)->attachments()->findOrFail($id)->uploaded_by);
        $url = "/api/v1/job-order-items/{$this->row->id}";

        Passport::actingAs($uploader);
        $this->putJson($url, ['description' => 'By the uploader'])->assertOk()->assertJsonPath('data.attachments.0.can_download', true);

        $this->actAs('Ops');
        $this->putJson($url, ['description' => 'By a colleague'])->assertOk()->assertJsonPath('data.attachments.0.can_download', false);

        $this->actAs('Finance');
        $this->putJson($url, ['cost' => '70.00'])->assertOk()->assertJsonPath('data.attachments.0.can_download', true);
    }

    public function test_an_item_without_files_has_an_empty_list(): void
    {
        $this->actAs('Ops');

        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('data.0.attachments', []);
    }

    public function test_the_flag_agrees_with_what_the_download_endpoint_answers(): void
    {
        $id = $this->upload('Ops');

        foreach (['Ops', 'PR', 'Finance', 'Admin'] as $role) {
            $flag = $this->canDownloadFor($role);
            $status = $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->getStatusCode();

            $this->assertSame($flag ? 200 : 403, $status, $role);
        }
    }

    public function test_regranting_costs_view_turns_the_flag_on_for_that_role(): void
    {
        $this->upload('Ops');
        $this->assertFalse($this->canDownloadFor('PR'));

        $registry = app(PermissionRegistry::class);
        $matrix = $registry->matrix();
        $matrix['costs.view'][] = 'PR';
        $registry->update($matrix, 'test');

        $this->assertTrue($this->canDownloadFor('PR'));
    }

    public function test_regranting_costs_view_opens_the_receipt_to_that_role(): void
    {
        $id = $this->upload('Ops');
        $this->actAs('PR');
        $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->assertForbidden();

        $registry = app(PermissionRegistry::class);
        $matrix = $registry->matrix();
        $matrix['costs.view'][] = 'PR';
        $registry->update($matrix, 'test');

        $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->assertOk();
    }

    /* ── the capability list and the saved matrix ──────────────────────────── */

    public function test_auth_me_lists_the_new_capabilities_per_role(): void
    {
        $expected = [
            'Admin' => [['jobitems.create', 'jobitems.price', 'costs.view'], []],
            'Ops' => [['jobitems.create'], ['jobitems.price', 'costs.view']],
            'PR' => [['jobitems.create'], ['jobitems.price', 'costs.view']],
            'Finance' => [['jobitems.price', 'costs.view'], ['jobitems.create']],
        ];

        foreach ($expected as $role => [$has, $hasNot]) {
            $this->actAs($role);
            $permissions = $this->getJson('/api/v1/auth/me')->assertOk()->json('permissions');

            foreach ($has as $capability) {
                $this->assertContains($capability, $permissions, "$role should hold $capability");
            }
            foreach ($hasNot as $capability) {
                $this->assertNotContains($capability, $permissions, "$role must not hold $capability");
            }
            $this->assertNotContains('requests.create', $permissions);
        }
    }

    public function test_the_roles_screen_lists_both_groups_and_no_old_name(): void
    {
        $this->actAs('Admin');
        $byKey = collect($this->getJson('/api/v1/admin/permissions')->assertOk()->json('capabilities'))->keyBy('key');

        $this->assertSame(['Admin', 'Ops', 'PR'], $byKey['jobitems.create']['roles']);
        $this->assertSame('Operations', $byKey['jobitems.create']['group']);
        $this->assertSame(['Admin', 'Finance'], $byKey['jobitems.price']['roles']);
        $this->assertSame('Finance', $byKey['jobitems.price']['group']);
        $this->assertFalse($byKey['jobitems.price']['locked']);
        $this->assertArrayNotHasKey('requests.create', $byKey->all());
    }

    public function test_a_regrant_in_the_saved_matrix_is_honoured_both_ways(): void
    {
        $registry = app(PermissionRegistry::class);
        $matrix = $registry->matrix();
        $matrix['jobitems.price'][] = 'PR';                                                       // PR may now price ...
        $matrix['jobitems.create'] = array_values(array_diff($matrix['jobitems.create'], ['PR'])); // ... and may no longer add
        $registry->update($matrix, 'test');

        $this->actAs('PR');
        $this->putJson("/api/v1/job-order-items/{$this->row->id}", ['cost' => '80.00'])->assertOk();
        $this->putJson("/api/v1/job-order-items/{$this->row->id}", ['description' => 'x'])->assertForbidden();
        $this->postItem($this->jobOrder, $this->freeForm())->assertForbidden();
        $this->deleteJson("/api/v1/job-order-items/{$this->row->id}")->assertForbidden();
    }
}
