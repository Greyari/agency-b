<?php

namespace App\Services;

use App\Models\AgencyVessel;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\JobOrder;

/**
 * ============================================================================
 * Class InvoiceSnapshot
 * ============================================================================
 * Deskripsi: Pembangun struktur snapshot data eksternal (`client`, `job_order`,
 *            `bank`) yang dibekukan ke `invoices.issue_snapshot` saat penerbitan
 *            dan digunakan kembali oleh `InvoicePdf` agar tampilan draft dan versi
 *            terbit selalu konsisten.
 * ============================================================================
 */
final class InvoiceSnapshot
{
    /**
     * Menyusun snapshot data klien tertagih dari relasi `Client` atau fallback `owner_name`.
     *
     * @param  JobOrder  $jobOrder  Job order induk
     * @param  Client|null  $client  Model klien (termasuk soft-deleted)
     * @return array{name: ?string, address: ?string, contact_name: ?string, contact_email: ?string, contact_phone: ?string}
     */
    public static function client(JobOrder $jobOrder, ?Client $client): array
    {
        return [
            'name' => $client?->legal_name ?: $client?->name ?: $jobOrder->owner_name,
            'address' => $client?->billing_address,
            'contact_name' => $client?->contact_name,
            'contact_email' => $client?->contact_email,
            'contact_phone' => $client?->contact_phone,
        ];
    }

    /**
     * Menyusun snapshot ringkas detail job order dan kapal.
     *
     * @param  JobOrder  $jobOrder  Job order induk
     * @param  AgencyVessel|null  $vessel  Model kapal (termasuk soft-deleted)
     * @return array{jo_number: ?string, vessel_name: ?string, secondary_vessel_name: ?string, call_type: ?string, subject: ?string, flag: ?string, grt: ?string, location: ?string, eta: ?string, etd: ?string}
     */
    public static function jobOrder(JobOrder $jobOrder, ?AgencyVessel $vessel): array
    {
        return [
            'jo_number' => $jobOrder->jo_number,
            'vessel_name' => $jobOrder->vessel_name,
            'secondary_vessel_name' => $jobOrder->secondary_vessel_name,
            'call_type' => $jobOrder->call_type,
            'subject' => $jobOrder->subject ?: JobOrder::composeSubject(
                $jobOrder->vessel_name,
                $jobOrder->secondary_vessel_name,
                $jobOrder->call_type,
            ),
            'flag' => $vessel?->flag,
            'grt' => $vessel?->grt,
            'location' => $jobOrder->location,
            'eta' => $jobOrder->eta?->format('Y-m-d'),
            'etd' => $jobOrder->etd?->format('Y-m-d'),
        ];
    }

    /**
     * Menyusun snapshot detail rekening bank pembayaran.
     *
     * @param  BankAccount  $bank  Model rekening bank aktif
     * @return array{currency: string, bank_name: string, account_name: string, account_number: string, swift_code: ?string, branch: ?string, location: ?string}
     */
    public static function bank(BankAccount $bank): array
    {
        return $bank->only(['currency', 'bank_name', 'account_name', 'account_number', 'swift_code', 'branch', 'location']);
    }
}
