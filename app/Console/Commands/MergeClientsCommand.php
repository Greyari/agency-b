<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class MergeClientsCommand
 * ============================================================================
 * Deskripsi: Perintah Artisan (`agency:merge-clients`) untuk menggabungkan
 *            rekaman klien duplikat ke satu klien utama (survivor). Memindahkan
 *            job order (termasuk snapshot `owner_name`), memindahkan tarif katalog
 *            (`service_item_prices`), serta men-soft-delete klien duplikat.
 *
 * ALUR KERJA (CLIENT MERGE FLOW):
 * 1. Validasi keberadaan klien survivor dan seluruh ID klien duplikat.
 * 2. Periksa tabrakan periode tarif katalog (`priceCollisions()`) untuk item dan
 *    mata uang yang sama; batalkan tanpa perubahan bila ada bentrokan tanggal.
 * 3. Dalam transaksi ber-lock `ServiceItem` (urut ID): arahkan ulang `JobOrder`,
 *    pindahkan `ServiceItemPrice` satu per satu (untuk audit trail), lalu hapus
 *    klien duplikat.
 * ============================================================================
 */
class MergeClientsCommand extends Command
{
    // ============================================================================
    // 1. KONFIGURASI SIGNATURE (SIGNATURE)
    // ============================================================================

    /** @var string */
    protected $signature = 'agency:merge-clients
        {survivor : ID of the client to keep}
        {merged* : IDs of the duplicate clients to merge into the survivor}
        {--dry-run : Report what would change without writing anything}';

    /** @var string */
    protected $description = 'Merge duplicate clients into one survivor, re-pointing their job orders';

    // ============================================================================
    // 2. EKSEKUSI PERINTAH (COMMAND HANDLER)
    // ============================================================================

    /**
     * Memvalidasi argumen, mendeteksi bentrokan tarif, dan menjalankan penggabungan klien.
     *
     * @return int Kode keluar Artisan (`SUCCESS` atau `FAILURE`)
     */
    public function handle(): int
    {
        // [Tahap 1] Validasi survivor dan daftar ID klien yang akan digabungkan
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

        // [Tahap 2] Tampilkan ringkasan dampak sebelum eksekusi
        $affected = JobOrder::whereIn('owner_id', $mergedIds)->count();
        $prices = ServiceItemPrice::whereIn('client_id', $mergedIds)->count();

        $this->line("Survivor: {$survivor->name} ({$survivor->id})");
        foreach ($merged as $client) {
            $this->line("  merge:  {$client->name} ({$client->id})");
        }
        $this->line("Job orders to re-point: {$affected}");
        $this->line("Catalog prices to move: {$prices}");

        // [Tahap 3] Evaluasi bentrokan tarif (dry-run tanpa lock, atau transaksi nyata ber-lock)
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

    // ============================================================================
    // 3. HELPER TRANSAKSI & DETEKSI BENTROKAN TARIF (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Bagian tulis di dalam transaksi pemanggil. Mengunci `ServiceItem` terkait dalam
     * urutan ID yang sama dengan penulis harga API (`ServiceItemPriceController`),
     * memeriksa ulang bentrokan, lalu memindahkan job order, tarif, dan menghapus duplikat.
     *
     * @param  Client  $survivor  Klien utama yang dipertahankan
     * @param  list<string>  $mergedIds  Daftar ID klien duplikat
     * @return list<string> Daftar bentrokan tarif; kosong jika merge berhasil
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
     * Mencari pasangan tarif katalog yang akan tumpang tindih setelah penggabungan
     * (item dan mata uang sama, dimiliki oleh dua klien berbeda dengan rentang tanggal beririsan).
     *
     * @param  string  $survivorId  ID klien utama
     * @param  list<string>  $mergedIds  Daftar ID klien duplikat
     * @return list<string> Satu baris deskripsi per pasangan bertabrakan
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

    /**
     * Memeriksa apakah dua rentang tanggal berlaku tarif saling beririsan (inklusif).
     *
     * @param  ServiceItemPrice  $a  Tarif pertama
     * @param  ServiceItemPrice  $b  Tarif kedua
     * @return bool True jika ada minimal satu hari beririsan
     */
    private function overlap(ServiceItemPrice $a, ServiceItemPrice $b): bool
    {
        $aFrom = $a->valid_from->format('Y-m-d');
        $bFrom = $b->valid_from->format('Y-m-d');
        $aTo = $a->valid_to?->format('Y-m-d');
        $bTo = $b->valid_to?->format('Y-m-d');

        return ($aTo === null || $aTo >= $bFrom) && ($bTo === null || $bTo >= $aFrom);
    }

    /**
     * Memformat periode berlaku tarif untuk pesan diagnostik CLI.
     *
     * @param  ServiceItemPrice  $price  Tarif katalog
     * @return string Rentang tanggal terbaca manusia
     */
    private function period(ServiceItemPrice $price): string
    {
        return $price->valid_from->format('Y-m-d').' to '.($price->valid_to?->format('Y-m-d') ?? 'open end');
    }
}
