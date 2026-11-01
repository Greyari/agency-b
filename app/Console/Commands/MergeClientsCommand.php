<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\JobOrder;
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

        $this->line("Survivor: {$survivor->name} ({$survivor->id})");
        foreach ($merged as $client) {
            $this->line("  merge:  {$client->name} ({$client->id})");
        }
        $this->line("Job orders to re-point: {$affected}");

        if ($this->option('dry-run')) {
            $this->info('Dry run — nothing written.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($survivor, $mergedIds) {
            JobOrder::whereIn('owner_id', $mergedIds)->update([
                'owner_id' => $survivor->id,
                'owner_name' => $survivor->name,
            ]);

            Client::whereIn('id', $mergedIds)->delete();
        });

        $this->info("Merged {$merged->count()} client(s) into {$survivor->name}.");

        return self::SUCCESS;
    }
}
