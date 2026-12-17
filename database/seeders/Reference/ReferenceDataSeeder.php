<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;

/** Steps 1-2 and the full country/currency catalogs: all country-level reference data. Run: php artisan db:seed --class="Database\Seeders\Reference\ReferenceDataSeeder" */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            CountrySeeder::class, CountryCatalogSeeder::class,
            CurrencySeeder::class, CurrencyCatalogSeeder::class, LicenseTypeSeeder::class,
            IdentityDocumentTypeSeeder::class, TaxCodeSeeder::class,
            AdministrativeAreaSeeder::class, PublicHolidaySeeder::class,
        ]);
    }
}
