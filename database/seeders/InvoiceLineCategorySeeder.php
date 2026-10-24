<?php

namespace Database\Seeders;

use App\Models\InvoiceLineCategory;
use Illuminate\Database\Seeder;

class InvoiceLineCategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = [
            'Hotel Accomodation',
            'Hospitalization',
            'Apply PKKA',
            'Visa',
            'Immigration',
            // Port-agency services, as itemised on the AST proforma invoices.
            'Clearance In/Out CIQP',
            'Port Dues/Labuh',
            'Pilotage & Tug Escort',
            'Agency Fee',
        ];

        foreach ($categories as $category) {
            InvoiceLineCategory::firstOrCreate(['name' => $category]);
        }
    }
}
