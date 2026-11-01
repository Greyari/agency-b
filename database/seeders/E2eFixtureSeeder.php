<?php

namespace Database\Seeders;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\JobOrder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Bulk fixtures for the Playwright suite in agency-web-react/e2e: enough clients, vessels and job orders
 * to prove that dropdowns and lists behave with thousands of rows.
 *
 * Refuses to run anywhere except a SQLite database, so it can never be pointed at the demo or production
 * PostgreSQL by accident. Idempotent: rows carry the "E2E " name prefix and only the missing ones are added.
 *
 *   php artisan db:seed --class=E2eFixtureSeeder          (E2E_CLIENTS / E2E_VESSELS / E2E_JOB_ORDERS tune the counts)
 */
class E2eFixtureSeeder extends Seeder
{
    private const PREFIX = 'E2E ';

    /** @var array{0: int, 1: int, 2: int}|null */
    private ?array $counts = null;

    /** Override the env-driven counts (used by the test suite). */
    public function withCounts(int $clients, int $vessels, int $jobOrders): static
    {
        $this->counts = [$clients, $vessels, $jobOrders];

        return $this;
    }

    public function run(): void
    {
        if (config('database.default') !== 'sqlite') {
            throw new RuntimeException(
                'E2eFixtureSeeder only runs on SQLite (database.default='.config('database.default').'). '
                .'It creates thousands of throw-away rows and must never touch a shared database.'
            );
        }

        mt_srand(42);
        [$clients, $vessels, $calls] = $this->counts ?? [
            (int) env('E2E_CLIENTS', 1500),
            (int) env('E2E_VESSELS', 1200),
            (int) env('E2E_JOB_ORDERS', 400),
        ];

        DB::transaction(function () use ($clients, $vessels, $calls) {
            $this->clients($clients);
            $this->vessels($vessels);
            $this->jobOrders($calls);
        });
    }

    private function clients(int $wanted): void
    {
        $have = Client::where('name', 'like', self::PREFIX.'%')->count();
        for ($i = $have + 1; $i <= $wanted; $i++) {
            Client::create([
                'name' => sprintf('%s%s %s %s #%04d', self::PREFIX, $this->word(), $this->word(), $this->kind(), $i),
                'contact_name' => 'Contact '.$i,
                'contact_email' => "contact{$i}@example.test",
                'is_active' => true,
            ]);
        }
    }

    private function vessels(int $wanted): void
    {
        $have = AgencyVessel::where('name', 'like', self::PREFIX.'%')->count();
        for ($i = $have + 1; $i <= $wanted; $i++) {
            AgencyVessel::create([
                'name' => sprintf('%sMV %s %s %04d', self::PREFIX, strtoupper($this->word()), strtoupper($this->word()), $i),
                'flag' => ['SG', 'PA', 'LR', 'MH', 'ID', 'HK'][mt_rand(0, 5)],
                'grt' => (string) mt_rand(500, 90000),
                'is_active' => true,
            ]);
        }
    }

    private function jobOrders(int $wanted): void
    {
        $have = JobOrder::where('vessel_name', 'like', self::PREFIX.'%')->count();
        $vessels = AgencyVessel::where('name', 'like', self::PREFIX.'%')->orderBy('name')->get();
        $clients = Client::where('name', 'like', self::PREFIX.'%')->orderBy('name')->get();
        if ($vessels->isEmpty() || $clients->isEmpty()) {
            return;
        }

        $statuses = ['enquiry', 'ongoing', 'departed', 'lost'];
        for ($i = $have; $i < $wanted; $i++) {
            $vessel = $vessels[$i % $vessels->count()];
            $client = $clients[mt_rand(0, $clients->count() - 1)];
            $eta = now()->addDays(mt_rand(-60, 30));

            JobOrder::create([
                'agency_vessel_id' => $vessel->id,
                'vessel_name' => $vessel->name,
                'owner_id' => $client->id,
                'owner_name' => $client->name,
                'status' => $statuses[$i % 4],
                'eta' => $eta->toDateString(),
                'etd' => $eta->copy()->addDays(mt_rand(1, 10))->toDateString(),
                'location' => ['Batam Anchorage', 'Karimun', 'Singapore OPL', 'Nongsa'][mt_rand(0, 3)],
            ]);
        }
    }

    private function word(): string
    {
        $words = ['Pacific', 'Eastern', 'Global', 'Ocean', 'Star', 'Maritime', 'Harbour', 'Anchor', 'Neptune', 'Orient',
            'Golden', 'Silver', 'Blue', 'Atlantic', 'Nusantara', 'Sentosa', 'Batam', 'Karimun', 'Straits', 'Horizon'];

        return $words[mt_rand(0, count($words) - 1)];
    }

    private function kind(): string
    {
        $kinds = ['Shipping Pte Ltd', 'Marine Services', 'Offshore Ltd', 'Tankers Co', 'Navigation SA', 'Lines', 'Bulk Carriers'];

        return $kinds[mt_rand(0, count($kinds) - 1)];
    }
}
