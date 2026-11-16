<?php

namespace App\Services;

use App\Models\AgencyVessel;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\JobOrder;

/**
 * What an invoice prints about the world outside it, in the one shape it is frozen in at issue (`invoices.issue_snapshot`) and
 * read back from by the PDF. A draft has no snapshot: the PDF builds the same arrays from live data, through these same
 * functions, so a draft and the invoice it becomes cannot disagree about the shape.
 */
final class InvoiceSnapshot
{
    /** @return array{name: ?string, address: ?string, contact_name: ?string, contact_email: ?string} */
    public static function client(JobOrder $jobOrder, ?Client $client): array
    {
        return [
            'name' => $client?->legal_name ?: $client?->name ?: $jobOrder->owner_name,
            'address' => $client?->billing_address,
            'contact_name' => $client?->contact_name,
            'contact_email' => $client?->contact_email,
        ];
    }

    /** @return array{jo_number: ?string, vessel_name: ?string, flag: ?string, grt: ?string, location: ?string, eta: ?string, etd: ?string} */
    public static function jobOrder(JobOrder $jobOrder, ?AgencyVessel $vessel): array
    {
        return [
            'jo_number' => $jobOrder->jo_number,
            'vessel_name' => $jobOrder->vessel_name,
            'flag' => $vessel?->flag,
            'grt' => $vessel?->grt,
            'location' => $jobOrder->location,
            'eta' => $jobOrder->eta?->format('Y-m-d'),
            'etd' => $jobOrder->etd?->format('Y-m-d'),
        ];
    }

    /** @return array{currency: string, bank_name: string, account_name: string, account_number: string, swift_code: ?string, branch: ?string} */
    public static function bank(BankAccount $bank): array
    {
        return $bank->only(['currency', 'bank_name', 'account_name', 'account_number', 'swift_code', 'branch']);
    }
}
