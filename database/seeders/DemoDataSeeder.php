<?php

namespace Database\Seeders;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\FollowUp;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\PortCall;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo jobs for a walkthrough, taken from the PT. AST sample invoices in
 * Agency/sample-invoice. Never part of DatabaseSeeder or the container entrypoint:
 * run it with `php artisan agency:seed-demo`, remove it with `agency:purge-demo`.
 *
 * Every row it creates carries created_by = MARKER, which is what the purge keys on.
 * Invoice numbers are prefixed DEMO- so they can never collide with real AST.INV
 * numbers, and next-number ignores them (it reads the leading counter as 0).
 *
 * Amounts are the sample's own. HPP (cost) is filled only for reimbursed receipts,
 * where the sample states the receipt amount; the samples carry no cost for agency
 * services, so those lines stay at 0 rather than invent a figure. Crew names on the
 * TAHA ASSAFA receipts are left out: they are personal data.
 */
class DemoDataSeeder extends Seeder
{
    public const MARKER = 'demo-seed';

    private const CIQP = 'Clearance In/Out CIQP';

    private const DUES = 'Port Dues/Labuh';

    private const PILOT = 'Pilotage & Tug Escort';

    private const FEE = 'Agency Fee';

    private const PKKA = 'Apply PKKA';

    /** @var array<string, string> category name → id */
    private array $categories = [];

    public function run(): void
    {
        $this->call(InvoiceLineCategorySeeder::class);
        $this->categories = InvoiceLineCategory::pluck('id', 'name')->all();

        DB::transaction(function () {
            foreach ($this->jobs() as $job) {
                $this->seedJob($job);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function seedJob(array $job): void
    {
        $exists = PortCall::withTrashed()
            ->where('created_by', self::MARKER)
            ->where('vessel_name', $job['vessel'])
            ->exists();

        if ($exists) {
            return;
        }

        $client = $this->client($job['client']);
        $vessel = $this->vessel($job['vessel'], $job['grt']);

        $call = new PortCall([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'owner_id' => $client->id,
            'owner_name' => $client->name,
            ...$job['call'],
        ]);
        $call->created_by = self::MARKER;
        $call->save();

        // As in the app: every port call is born with its master draft.
        $draft = $call->openDraft(self::MARKER);

        foreach ($job['follow_ups'] ?? [] as [$date, $note]) {
            $followUp = new FollowUp(['port_call_id' => $call->id, 'follow_up_date' => $date, 'note' => $note]);
            $followUp->created_by = self::MARKER;
            $followUp->save();
        }

        // PR requests: description and category only; Finance prices them.
        foreach ($job['requests'] ?? [] as $i => [$description, $category]) {
            $draft->lines()->create($this->line($description, $category, 0, 0, $i));
        }

        foreach ($job['invoices'] ?? [] as $i => $header) {
            // The first invoice is the master draft, numbered and filled by Finance.
            $invoice = $i === 0 ? $draft : new Invoice(['port_call_id' => $call->id]);
            $invoice->fill([
                ...$header,
                'client_id' => $client->id,
                'billed_to' => $client->name,
                'sent_at' => $header['status'] === 'draft' ? null : $header['invoice_date'],
                'paid_at' => $header['status'] === 'paid' ? now() : null,
            ]);
            $invoice->created_by = self::MARKER;
            $invoice->save();

            foreach ($job['lines'] as $n => [$description, $category, $amount, $cost]) {
                $invoice->lines()->create($this->line($description, $category, $amount, $cost, $n));
            }
            $invoice->recalculateTotal();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function line(string $description, ?string $category, float $amount, float $cost, int $sort): array
    {
        return [
            'description' => $description,
            'category_id' => $category === null ? null : $this->categories[$category],
            'amount' => $amount,
            'cost' => $cost,
            'sort_order' => $sort,
        ];
    }

    /**
     * Reuse an existing client of the same name (the unique index ignores case).
     *
     * @param  array{name: string, address: string}  $data
     */
    private function client(array $data): Client
    {
        $existing = Client::whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->first();
        if ($existing) {
            return $existing;
        }

        $client = new Client(['name' => $data['name'], 'billing_address' => $data['address'], 'is_active' => true]);
        $client->created_by = self::MARKER;
        $client->save();

        return $client;
    }

    private function vessel(string $name, ?string $grt): AgencyVessel
    {
        $existing = AgencyVessel::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($existing) {
            return $existing;
        }

        $vessel = new AgencyVessel(['name' => $name, 'grt' => $grt, 'is_active' => true]);
        $vessel->created_by = self::MARKER;
        $vessel->save();

        return $vessel;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function jobs(): array
    {
        $pilotageTariff = "Fixed Tariff : 1 x IDR 1,399,200.00 x 100%\n"
            ."Variable Tariff : 1 x 1455 Grt x IDR 488 x 100%\n"
            .'Minimum Tariff Charge IDR 2,400,000.00/Trip';

        return [
            // 0376-AST.INV.V.2026 - MACDOW 5.xlsx, sheet "Sheet1 (2)": proforma, IDR.
            [
                'vessel' => 'TB. 1000-07 tow MACDOW 5',
                'grt' => '1455',
                'client' => [
                    'name' => 'PT. McConnell Dowell Services',
                    'address' => "Jl. Sei Binti, RT. 003/RW. 019, Kel. Tanjung Uncang, Kec. Batu Aji\nBatam 29424, Indonesia",
                ],
                'call' => [
                    'status' => 'departed', 'eta' => '2025-12-28', 'etd' => '2026-04-22',
                    'location' => 'PT. ASL Shipyard Indonesia',
                ],
                'follow_ups' => [
                    ['2026-05-06', 'Proforma DEMO-0376/AST.INV/V/2026 sent to the Account Department.'],
                ],
                'invoices' => [
                    ['invoice_number' => 'DEMO-0376/AST.INV/V/2026', 'type' => 'proforma', 'currency' => 'IDR',
                        'invoice_date' => '2026-05-06', 'status' => 'sent'],
                ],
                'lines' => [
                    ["Portdues MACDOW 5 for 28.12.2025 - 06.04.2026 at PT. McConnell Dowell Service\nAnchoring dues for a block of 10 days\nAnchoring : 10 x 1455 Grt x US$ 0.11 x 100%", self::DUES, 21126600, 0],
                    ["Pilotage for vessel Departure from PT. McConnell Dowell Service\n{$pilotageTariff}", self::PILOT, 2400000, 0],
                    ["Pilotage for vessel Arrival to PT. ASL Shipyard Indonesia\n{$pilotageTariff}", self::PILOT, 2400000, 0],
                    ['Pilot On Board Premium for arrival and departure', self::PILOT, 7750000, 0],
                    ['Apply PKKA (Seacom routine permit) For Shifting Permit', self::PKKA, 4340000, 0],
                    ['Apply shifting permit PT. McConnell Dowell to PT. ASL Shipyard (MACDOW 5)', null, 3875000, 0],
                    ['Apply shifting permit PT. McConnell Dowell to PT. ASL Shipyard (TB 1000-07)', null, 3875000, 0],
                    ['Shifting Permit: Dispensation & Coordination shifting permit for foreign flag vessel MACDOW 5', null, 39000000, 0],
                    ['Shifting Permit: Coordination & escort shifting for foreign flag MACDOW 5 (after discount)', null, 39000000, 0],
                    ["TOWING JOB — NUSANTARA ABADI 1\nTowing MACDOW 5 from PT. ASL Shipyard to PT. McConnell Dowell Services to PT. ASL Shipyard\nCharges : IDR 16,500,000.00/hour (7.83 hours) = IDR 129,195,000 - IDR 82,500,000 (already invoiced to ASL Shipyard)", self::PILOT, 46695000, 0],
                    ['Outward clearance for Customs Immigration Quarantine and Port', self::CIQP, 11250000, 0],
                    ["4 Months Agency Fee (28.12.2025 - 22.04.2026)\nIDR 11,000,000.00/month (after discount)", self::FEE, 44000000, 0],
                    ["Portdues MACDOW 5 for 06.04.2026 - 22.04.2026 at PT. ASL Shipyard Indonesia\nAnchoring dues for a block of 10 days\nAnchoring : 2 x 1455 Grt x US$ 0.11 x 100%", self::DUES, 4225320, 0],
                    ["Pilotage for vessel Departure\n{$pilotageTariff}", self::PILOT, 2400000, 0],
                    ['Pilot On Board Premium for departure', self::PILOT, 3875000, 0],
                    ["Lightdues MACDOW 5 for 28.12.2025 - 22.04.2026\nLightdues : 4 x 1455 Grt x IDR 503", self::DUES, 2927460, 0],
                    ['Vessel Traffic Service : 1 - 5000 Grt = IDR 295,840.00', self::DUES, 295840, 0],
                    ['Apply PKKA (Seacom routine permit) (Vessel Departure) for Macdow 5', self::PKKA, 4340000, 0],
                    ['Apply PKKA (Seacom routine permit) (Vessel Departure) for TB 1000-07', self::PKKA, 4340000, 0],
                    ['Dispensation of Certificate WRC (Cert only copy version)', null, 18900000, 0],
                    ['Dispensation of Certificate COR (Cert only copy version)', null, 23625000, 0],
                ],
            ],
            // 0354.AST.INV.IV.2026 - TAHA ASSAFA.xlsx, sheet "Sheet1 (2)": invoice, USD. Shown
            // as a sent proforma plus its paid final under one number, so the reports can be
            // seen counting the job once. Receipt groups are summed; crew names omitted.
            [
                'vessel' => 'MV TAHA ASSAFA',
                'grt' => '2534',
                'client' => [
                    'name' => 'JASA MERIN (MALAYSIA) SDN BHD',
                    'address' => "No. 7776 Jalan Kubang Kurus, 24000 Kemaman\nTerengganu Darul Iman, Malaysia",
                ],
                'call' => ['status' => 'departed', 'eta' => '2026-01-14', 'etd' => '2026-05-22'],
                'follow_ups' => [
                    ['2026-05-12', 'Invoice DEMO-0354/AST.INV/V/2026 issued.'],
                ],
                'invoices' => [
                    ['invoice_number' => 'DEMO-0354/AST.INV/V/2026', 'type' => 'proforma', 'currency' => 'USD',
                        'invoice_date' => '2026-05-12', 'status' => 'sent'],
                    ['invoice_number' => 'DEMO-0354/AST.INV/V/2026', 'type' => 'final', 'currency' => 'USD',
                        'invoice_date' => '2026-05-12', 'status' => 'paid'],
                ],
                'lines' => [
                    ["Inward/Outward clearance for Customs Immigration Quarantine and Port\nafter disc. 5%", self::CIQP, 950, 0],
                    ["5 Months Agency Fee (14.01.2026 - 22.05.2026)\nafter disc. 5%", self::FEE, 3750, 0],
                    ["Portdues MV TAHA ASSAFA for 14.01.2026 - 22.05.2026\nAnchoring dues for a block of 10 days\nAnchoring : 12 x 2534 Grt x US$ 0.11 x 100%", self::DUES, 836.22, 0],
                    ["Pilotage for vessel Arrival and Departure\nFixed Tariff : 2 x US$106.00 x 100%", self::PILOT, 212, 0],
                    ["Pilotage for vessel Arrival and Departure\nVariable Tariff : 2 x 2534 Grt x US$ 0.037 x 100%", self::PILOT, 187.52, 0],
                    ["Lightdues for 14.01.2026 - 22.05.2026\nLightdues for a block of 30 days\nLightdues : 5 x 2534 Grt x US$ 0.034", self::DUES, 430.78, 0],
                    ['Vessel Traffic Service : 1 - 5.000 Grt = US$20.00', self::DUES, 20, 0],
                    ["Apply PKKA (Seacom routine permit) (Vessel Arrival)\nafter disc. 5%", self::PKKA, 95, 0],
                    ["Apply PKKA (Seacom routine permit) (For Sea Trial Permit)\nafter disc. 5%", self::PKKA, 95, 0],
                    ["Apply PKKA (Seacom routine permit) (For Dahsuskim Permit)\nafter disc. 5%", self::PKKA, 95, 0],
                    ["Apply PKKA (Seacom routine permit) (Vessel Departure)\nafter disc. 5%", self::PKKA, 95, 0],
                    ["Apply Sea trial permit\nafter disc. 5%", null, 950, 0],
                    ["Apply Ship Sanitation Control Exemption Certificate (SSCEC)\nafter disc. 5%", null, 223.25, 0],
                    ["Hospitalization cost for crew at RS Awal Bross Batam\n16 receipts, IDR converted at IDR 14,000.00", 'Hospitalization', 1306.12, 1306.12],
                    ['15% agent handling charges from total hospitalization cost', 'Hospitalization', 195.92, 0],
                    ["Hotel Accomodation at Holiday Inn Hotel\n9 receipts, IDR converted at IDR 14,000.00", 'Hotel Accomodation', 12647.49, 12647.49],
                    ['15% agent handling charges from total hotel cost', 'Hotel Accomodation', 1897.12, 0],
                ],
            ],
            // 0376-AST.INV.V.2026 - MACDOW 5.xlsx, sheet "Sheet1" (an earlier USD proforma):
            // still alongside, with PR requests waiting on the master draft for Finance to price.
            [
                'vessel' => 'YEW CHOON 7 tow YEW CHOON MARINE 12',
                'grt' => '298 + 2581',
                'client' => [
                    'name' => 'YEW CHOON PTE LTD',
                    'address' => 'No 8, Pioneer Sector 1, Singapore 628420',
                ],
                'call' => ['status' => 'ongoing', 'eta' => '2023-10-02'],
                'requests' => [
                    ['Inward/Outward clearance for Customs Immigration Quarantine and Port', self::CIQP],
                    ['Agency Fee', self::FEE],
                    ['Pilotage for vessel Arrival', self::PILOT],
                    ['Escort Tug for vessel on Arrival', self::PILOT],
                    ['Apply PKKA (Seacom routine permit) (Vessel Arrival) for YEW CHOON 7', self::PKKA],
                ],
                'lines' => [],
            ],
        ];
    }
}
