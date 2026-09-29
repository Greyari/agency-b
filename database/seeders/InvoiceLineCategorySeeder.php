<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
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
            \App\Models\InvoiceLineCategory::firstOrCreate(['name' => $category]);
        }
    }
}
