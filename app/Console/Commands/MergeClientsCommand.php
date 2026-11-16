<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Merge duplicate clients into one survivor.
 *
 * The same principal is often entered twice under slightly different names, so
 * its job orders end up split across two `clients` rows. This re-points every
 * job order to the survivor and soft-deletes the duplicates.
 *
 * `job_orders.owner_name` is a denormalised snapshot taken when the call was
 * created, so it is rewritten too — otherwise the board and the invoices would
 * keep showing the merged-away spelling.
 *
 * Catalog prices (service_item_prices) of the merged clients move to the survivor
 * as well. Two clients' price lists may overlap in time for the same item and
 * currency, which would leave the survivor with two prices for one day: the
 * command then stops before changing anything and names the colliding items, so
 * the operator can end or delete one of the prices first.
 */
class MergeClientsCommand extends Command
{
    protected $signature = 'agency:merge-clients
        {survivor : ID of the client to keep}
        {merged* : IDs of the duplicate clients to merge into the survivor}
        {--dry-run : Report what would change without writing anything}';

    protected $description = 'Merge duplicate clients into one survivor, re-pointing their job orders';

    public function handle(): int
    {
        $survivorId = $this->argument('survivor');
        $mergedIds = array_values(array_filter(
            $this->argument('merged'),
            fn (string $id) => $id !== $survivorId,
        ));

        $survivor = Client::find($survivorId);

        if ($survivor === null) {
            $this->error("Survivor client {$survivorId} not found.");

            return self::FAILURE;
        }

        if ($mergedIds === []) {
            $this->error('No clients to merge (the survivor cannot be merged into itself).');

            return self::FAILURE;
        }

        $merged = Client::whereIn('id', $mergedIds)->get();
        $missing = array_diff($mergedIds, $merged->pluck('id')->all());

        // Refuse a partial merge: silently skipping an unknown id would leave
        // the operator believing every duplicate was folded in.
        if ($missing !== []) {
            $this->error('Unknown client id(s): '.implode(', ', $missing));

            return self::FAILURE;
        }

        $affected = JobOrder::whereIn('owner_id', $mergedIds)->count();
        $prices = ServiceItemPrice::whereIn('client_id', $mergedIds)->count();

        $this->line("Survivor: {$survivor->name} ({$survivor->id})");
        foreach ($merged as $client) {
            $this->line("  merge:  {$client->name} ({$client->id})");
        }
        $this->line("Job orders to re-point: {$affected}");
        $this->line("Catalog prices to move: {$prices}");

        if ($this->option('dry-run')) {
            // Writes nothing, so it needs no locks. A dry run that promised a merge the real run refuses is useless.
            $collisions = $this->priceCollisions($survivor->id, $mergedIds);
        } else {
            $collisions = DB::transaction(fn () => $this->merge($survivor, $mergedIds));
        }

        if ($collisions !== []) {
            $this->error('Cannot merge: these catalog items would end up with two prices for the same day. '
                .'End or delete one of each pair, then run the merge again. Nothing was changed.');

            foreach ($collisions as $collision) {
                $this->line("  {$collision}");
            }

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run — nothing written.');

            return self::SUCCESS;
        }

        $this->info("Merged {$merged->count()} client(s) into {$survivor->name}.");

        return self::SUCCESS;
    }

    /**
     * The write half, run inside the caller's transaction. Takes the same row lock on every involved catalog item that
     * each price writer of the API takes (ServiceItemPriceController), in id order, and only then checks for collisions,
     * so a price created through the API meanwhile cannot slip between the check and the move. Returns the collisions;
     * when there are any, nothing has been written.
     *
     * The items are the ones that hold a price of the survivor or of a merged client when the transaction starts: a
     * collision needs two of those clients on one item, so an item outside this set has nothing to collide.
     *
     * @param  list<string>  $mergedIds
     * @return list<string>
     */
    private function merge(Client $survivor, array $mergedIds): array
    {
        $itemIds = ServiceItemPrice::whereIn('client_id', [$survivor->id, ...$mergedIds])
            ->distinct()
            ->pluck('service_item_id')
            ->all();

        ServiceItem::whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get();

        if (($collisions = $this->priceCollisions($survivor->id, $mergedIds)) !== []) {
            return $collisions;
        }

        JobOrder::whereIn('owner_id', $mergedIds)->update([
            'owner_id' => $survivor->id,
            'owner_name' => $survivor->name,
        ]);

        // One by one, so each move leaves its own audit row (a price list is commercial data).
        ServiceItemPrice::whereIn('client_id', $mergedIds)->get()
            ->each(fn (ServiceItemPrice $price) => $price->update(['client_id' => $survivor->id]));

        Client::whereIn('id', $mergedIds)->delete();

        return [];
    }

    /**
     * Pairs of catalog prices that would overlap once the merged clients' prices belong to the survivor: the same
     * item and currency, held by two DIFFERENT clients among the survivor and the merged ones, with a shared day.
     * Periods are inclusive and a missing end is open-ended. Overlaps inside one client's own list are not the
     * merge's doing and are not reported.
     *
     * @param  list<string>  $mergedIds
     * @return list<string> one line per colliding pair
     */
    private function priceCollisions(string $survivorId, array $mergedIds): array
    {
        $rows = ServiceItemPrice::with('item:id,code')
            ->whereIn('client_id', [$survivorId, ...$mergedIds])
            ->get()
            ->groupBy(fn (ServiceItemPrice $price) => $price->service_item_id.'|'.$price->currency);

        $collisions = [];

        foreach ($rows as $group) {
            $group = $group->values();

            foreach ($group as $i => $a) {
                foreach ($group->slice($i + 1) as $b) {
                    if ($a->client_id !== $b->client_id && $this->overlap($a, $b)) {
                        $collisions[] = sprintf(
                            '%s (%s): %s and %s',
                            $a->item->code, $a->currency, $this->period($a), $this->period($b),
                        );
                    }
                }
            }
        }

        return $collisions;
    }

    private function overlap(ServiceItemPrice $a, ServiceItemPrice $b): bool
    {
        $aFrom = $a->valid_from->format('Y-m-d');
        $bFrom = $b->valid_from->format('Y-m-d');
        $aTo = $a->valid_to?->format('Y-m-d');
        $bTo = $b->valid_to?->format('Y-m-d');

        return ($aTo === null || $aTo >= $bFrom) && ($bTo === null || $bTo >= $aFrom);
    }

    private function period(ServiceItemPrice $price): string
    {
        return $price->valid_from->format('Y-m-d').' to '.($price->valid_to?->format('Y-m-d') ?? 'open end');
    }
}
