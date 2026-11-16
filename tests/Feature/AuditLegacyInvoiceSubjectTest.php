<?php

namespace Tests\Feature;

use App\Models\AuditExport;
use App\Models\User;
use App\Services\AuditExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * B6 rebuilt the invoice tables; the audit rows of the old ones stay (spec §9: the trail is append-only). They name subjects that
 * no longer exist, or a class that is gone: the screens and exports read the class NAME and must never try to load the subject.
 */
final class AuditLegacyInvoiceSubjectTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSES = [
        'App\Models\Invoice' => 'Invoice',
        'App\Models\InvoiceLine' => 'InvoiceLine',
        'App\Models\InvoiceLineAttachment' => 'InvoiceLineAttachment',
    ];

    /** @var array<string, string> subject class => the id it was written with */
    private array $ids = [];

    /** @var list<int> the activity_log ids of the three rows written here */
    private array $rowIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.attachments' => 'local']);
        Storage::fake('local');

        // The way spatie wrote them before B6: a cost on the line, the old invoice total, ids that point at nothing.
        foreach (self::CLASSES as $class => $basename) {
            $this->ids[$class] = (string) Str::uuid7();
            $this->rowIds[] = DB::table('activity_log')->insertGetId([
                'log_name' => 'data',
                'description' => $basename.' updated',
                'event' => 'updated',
                'subject_type' => $class,
                'subject_id' => $this->ids[$class],
                'attribute_changes' => json_encode(['attributes' => ['cost' => '40.00', 'amount' => '100.00', 'total' => '100.00'], 'old' => ['cost' => '10.00', 'amount' => '90.00', 'total' => '90.00']]),
                'properties' => json_encode([]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Passport::actingAs(User::factory()->create(['role' => 'Admin', 'is_active' => true]));
    }

    /** @return array<string, array<string, mixed>> keyed by subject class basename */
    private function listed(): array
    {
        return collect($this->getJson('/api/v1/audit/logs?per_page=100')->assertOk()->json('data'))->keyBy('subject_type')->all();
    }

    public function test_the_screen_lists_them_under_the_class_basename(): void
    {
        $rows = $this->listed();

        foreach (self::CLASSES as $class => $basename) {
            $this->assertArrayHasKey($basename, $rows, "{$class} is listed");
            $this->assertSame($this->ids[$class], $rows[$basename]['subject_id']);
            $this->assertSame($basename.' updated', $rows[$basename]['description']);
        }
    }

    public function test_the_old_values_are_still_readable_by_the_administrator(): void
    {
        $changes = collect($this->listed()['InvoiceLine']['changes'])->keyBy('field');

        $this->assertSame(['field' => 'cost', 'old' => '10.00', 'new' => '40.00'], $changes['cost']);
    }

    public function test_an_export_of_them_succeeds_even_for_a_class_that_no_longer_exists(): void
    {
        $this->assertFileDoesNotExist(app_path('Models/InvoiceLineAttachment.php'), 'the class is gone, as in production');
        $export = AuditExport::create(['user_id' => User::query()->value('id'), 'format' => 'csv', 'scope' => 'activity', 'filters' => [], 'status' => 'queued']);

        app(AuditExportBuilder::class)->build($export);

        $export->refresh();
        $this->assertSame('ready', $export->status);
        $this->assertSame(3, $export->row_count);
        $csv = Storage::disk('local')->get($export->path);
        foreach (self::CLASSES as $basename) {
            $this->assertStringContainsString($basename.' '.$this->ids[array_search($basename, self::CLASSES, true)], $csv);
        }
    }

    public function test_the_http_export_of_them_succeeds_too(): void
    {
        $id = $this->postJson('/api/v1/audit/exports', ['format' => 'csv'])->assertStatus(202)->json('id');

        $export = $this->getJson("/api/v1/audit/exports/{$id}")->assertOk()->assertJsonPath('status', 'ready')->json();
        $this->assertGreaterThanOrEqual(3, $export['rows'], 'the three old rows, and the row that records the export itself');
    }

    public function test_reading_and_exporting_leave_the_rows_exactly_as_they_were(): void
    {
        $rows = fn () => DB::table('activity_log')->whereIn('id', $this->rowIds)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $before = $rows();

        $this->listed();
        $this->getJson('/api/v1/audit/events')->assertOk();
        $this->postJson('/api/v1/audit/exports', ['format' => 'csv'])->assertStatus(202);

        $this->assertCount(3, $before);
        $this->assertSame($before, $rows(), 'append-only: nothing is rewritten');
        $this->assertSame(
            ['App\Models\Invoice', 'App\Models\InvoiceLine', 'App\Models\InvoiceLineAttachment'],
            array_column($rows(), 'subject_type'),
        );
    }

    public function test_the_event_list_still_works(): void
    {
        $this->getJson('/api/v1/audit/events')->assertOk()->assertJsonFragment(['updated']);
    }

    public function test_searching_and_filtering_by_their_event_does_not_load_a_subject(): void
    {
        $this->getJson('/api/v1/audit/logs?event=updated&search=InvoiceLine')->assertOk();
        $this->getJson('/api/v1/audit/logs?module=data')->assertOk()->assertJsonPath('total', fn ($total) => $total >= 3);
    }
}
