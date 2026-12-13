<?php

namespace Database\Seeders;

use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ClinicSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('locales') || ! Schema::hasTable('clinics')) {
            throw new RuntimeException(
                'ClinicSeeder requires the locales and clinics tables. Select your persistent database and run php artisan migrate before seeding.'
            );
        }

        $this->call(LocaleSeeder::class);

        $timestamp = now();

        DB::table('clinics')->insertOrIgnore([
            [
                'code' => 'DEMO-KABUL',
                'name' => 'Kabul Demo Dental Clinic',
                'short_name' => 'Kabul Demo',
                'facility_type' => ClinicFacilityType::DentalClinic->value,
                'ownership_type' => ClinicOwnershipType::Private->value,
                'default_locale_code' => 'en',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'code' => 'DEMO-HERAT',
                'name' => 'Herat Demo Dental Clinic',
                'short_name' => 'Herat Demo',
                'facility_type' => ClinicFacilityType::DentalClinic->value,
                'ownership_type' => ClinicOwnershipType::Private->value,
                'default_locale_code' => 'fa-AF',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);
    }
}
