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
        ];

        foreach ($categories as $category) {
            InvoiceLineCategory::firstOrCreate(['name' => $category]);
        }
    }
}
