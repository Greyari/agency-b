<?php

namespace Tests\Concerns;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\ServiceItem;
use Illuminate\Testing\TestResponse;

/** Rows and requests the job-sheet tests start from. Builds on the catalog fixtures. */
trait BuildsJobSheet
{
    use BuildsCatalog;

    /** A free-form item payload (no catalog item): the least a caller must send. @return array<string, mixed> */
    protected function freeForm(array $overrides = []): array
    {
        return array_merge([
            'description' => 'Launch boat transfer',
            'categoryId' => $this->category()->id,
            'source' => 'by_request',
            'serviceDate' => '2026-03-10',
        ], $overrides);
    }

    /** A catalog item payload. @return array<string, mixed> */
    protected function fromCatalog(ServiceItem $item, array $overrides = []): array
    {
        return array_merge(['serviceItemId' => $item->id, 'source' => 'contract', 'serviceDate' => '2026-03-10'], $overrides);
    }

    /** @param  array<string, mixed>  $payload */
    protected function postItem(JobOrder $jobOrder, array $payload): TestResponse
    {
        return $this->postJson("/api/v1/job-orders/{$jobOrder->id}/items", $payload);
    }

    /** @param  array<string, mixed>  $payload */
    protected function putItem(string $itemId, array $payload): TestResponse
    {
        return $this->putJson("/api/v1/job-order-items/{$itemId}", $payload);
    }

    /**
     * An item written straight to the model: no HTTP, no pricing rules. `$attributes` win over the defaults.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function itemRow(JobOrder $jobOrder, array $attributes = []): JobOrderItem
    {
        return JobOrderItem::create(array_merge([
            'job_order_id' => $jobOrder->id,
            'service_item_id' => null,
            'category_id' => $this->category()->id,
            'description' => 'Row item',
            'source' => 'by_request',
            'service_date' => '2026-03-10',
            'qty' => '1.000',
            'price_source' => 'manual',
        ], $attributes));
    }
}
