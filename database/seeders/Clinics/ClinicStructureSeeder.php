<?php

namespace Database\Seeders\Clinics;

use Illuminate\Database\Seeder;
use Database\Seeders\Reference\ReferenceDataSeeder;
use Database\Seeders\ClinicSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 4: structure of the two demo clinics created by ClinicSeeder: legal entity, active main
 * branch, addresses, contacts, working hours, settings, languages and translated names.
 * Idempotent: a table is only filled for a clinic or branch that has no row there yet.
 * Licenses, tax registrations, closures and UI overrides are intentionally not seeded.
 * Run with: php artisan db:seed --class="Database\Seeders\Clinics\ClinicStructureSeeder"
 */
class ClinicStructureSeeder extends Seeder
{
    private const LOCALES = ['en', 'fa-AF', 'ps-AF'];

    /** clinic code => details (phone/e-mail values are fictional). */
    private const CLINICS = [
        'DEMO-KABUL' => [
            'legal_name' => 'Kabul Demo Dental Services Ltd', 'registration_number' => 'DEMO-REG-0001',
            'area' => 'KAB', 'city' => 'Kabul', 'district' => 'Shahr-e Naw', 'street' => 'Demo Street 1',
            'phone' => '+93700000001', 'email' => 'kabul@example.test',
            'names' => ['en' => 'Kabul Demo Dental Clinic', 'fa-AF' => 'کلینیک دندان کابل (نمونه)', 'ps-AF' => 'د کابل د غاښونو کلینیک (نمونه)'],
            'branch' => ['en' => 'Kabul Main Branch', 'fa-AF' => 'شعبه مرکزی کابل', 'ps-AF' => 'د کابل مرکزي څانګه'],
        ],
        'DEMO-HERAT' => [
            'legal_name' => 'Herat Demo Dental Services Ltd', 'registration_number' => 'DEMO-REG-0002',
            'area' => 'HER', 'city' => 'Herat', 'district' => 'Jebrael', 'street' => 'Demo Street 2',
            'phone' => '+93700000002', 'email' => 'herat@example.test',
            'names' => ['en' => 'Herat Demo Dental Clinic', 'fa-AF' => 'کلینیک دندان هرات (نمونه)', 'ps-AF' => 'د هرات د غاښونو کلینیک (نمونه)'],
            'branch' => ['en' => 'Herat Main Branch', 'fa-AF' => 'شعبه مرکزی هرات', 'ps-AF' => 'د هرات مرکزي څانګه'],
        ],
    ];

    public function run(): void
    {
        $this->call([ClinicSeeder::class, ReferenceDataSeeder::class]);

        DB::transaction(function (): void {
            foreach (self::CLINICS as $code => $c) {
                $clinic = DB::table('clinics')->where('code', $code)->first();
                $this->seedClinic($clinic, $c);
            }
        });
    }

    private function seedClinic(object $clinic, array $c): void
    {
        $now = now();
        $areaId = DB::table('administrative_areas')->where(['country_code' => 'AF', 'area_code' => $c['area']])->value('id');

        $entityId = DB::table('clinic_legal_entities')->where(['clinic_id' => $clinic->id, 'legal_name' => $c['legal_name']])->value('id')
            ?? DB::table('clinic_legal_entities')->insertGetId([
                'clinic_id' => $clinic->id, 'country_code' => 'AF', 'legal_name' => $c['legal_name'],
                'registration_number' => $c['registration_number'], 'registration_status' => 'registered',
                'registered_at' => '2020-01-01', 'created_at' => $now, 'updated_at' => $now,
            ]);

        $branchId = DB::table('clinic_branches')->where(['clinic_id' => $clinic->id, 'code' => 'MAIN'])->value('id')
            ?? DB::table('clinic_branches')->insertGetId([
                'clinic_id' => $clinic->id, 'code' => 'MAIN', 'name' => $c['branch']['en'],
                'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul', 'currency_code' => 'AFN',
                'default_locale_code' => $clinic->default_locale_code, 'status' => 'active',
                'is_main_branch' => true, 'opened_on' => '2020-01-01', 'legal_entity_id' => $entityId,
                'created_at' => $now, 'updated_at' => $now,
            ]);

        if ($clinic->status === 'draft') {
            DB::table('clinics')->where('id', $clinic->id)->update(['status' => 'active', 'updated_at' => $now]);
        }

        $this->once('clinic_settings', ['clinic_id' => $clinic->id], [
            'default_dental_numbering_code' => 'fdi', 'default_paper_size' => 'A4',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->once('clinic_addresses', ['clinic_id' => $clinic->id], [
            'country_code' => 'AF', 'administrative_area_id' => $areaId, 'address_type' => 'head_office',
            'locality_name' => $c['city'], 'street_address' => $c['street'], 'created_at' => $now,
        ]);
        $this->once('clinic_contacts', ['clinic_id' => $clinic->id, 'contact_type' => 'phone'], [
            'contact_value' => $c['phone'], 'normalized_value' => $c['phone'], 'is_primary' => true, 'is_public' => true, 'created_at' => $now,
        ]);
        $this->once('clinic_contacts', ['clinic_id' => $clinic->id, 'contact_type' => 'email'], [
            'contact_value' => $c['email'], 'normalized_value' => $c['email'], 'is_primary' => true, 'is_public' => true, 'created_at' => $now,
        ]);

        $branch = ['clinic_id' => $clinic->id, 'branch_id' => $branchId];
        $this->once('branch_settings', ['branch_id' => $branchId], $branch + [
            'local_calendar_code' => 'persian', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->once('branch_addresses', ['branch_id' => $branchId], $branch + [
            'administrative_area_id' => $areaId, 'address_type' => 'operating', 'city_or_locality' => $c['city'],
            'district_or_neighborhood' => $c['district'], 'street_address' => $c['street'],
            'is_primary' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->once('branch_contacts', ['branch_id' => $branchId, 'contact_type' => 'phone'], $branch + [
            'contact_type' => 'phone', 'contact_value' => $c['phone'], 'normalized_value' => $c['phone'],
            'is_primary' => true, 'is_public' => true, 'created_at' => $now,
        ]);

        // Saturday to Wednesday 08:00-16:00, Thursday 08:00-12:00 (Friday closed).
        foreach ([5 => '16:00', 6 => '16:00', 0 => '16:00', 1 => '16:00', 2 => '16:00', 3 => '12:00'] as $weekday => $close) {
            $this->once('branch_working_hours', ['branch_id' => $branchId, 'weekday' => $weekday, 'shift_no' => 1], $branch + [
                'opens_at' => '08:00', 'closes_at' => $close, 'created_at' => $now,
            ]);
        }

        foreach (self::LOCALES as $locale) {
            $default = $locale === $clinic->default_locale_code;
            $this->once('clinic_supported_locales', ['clinic_id' => $clinic->id, 'locale_code' => $locale], [
                'is_enabled' => true, 'is_default' => $default, 'created_at' => $now,
            ]);
            $this->once('branch_supported_locales', ['branch_id' => $branchId, 'locale_code' => $locale], [
                'clinic_id' => $clinic->id, 'is_enabled' => true, 'is_default' => $default,
            ]);
            $this->once('clinic_translations', ['clinic_id' => $clinic->id, 'locale_code' => $locale], [
                'display_name' => $c['names'][$locale],
            ]);
            $this->once('branch_translations', ['branch_id' => $branchId, 'locale_code' => $locale], [
                'clinic_id' => $clinic->id, 'display_name' => $c['branch'][$locale],
            ]);
        }
    }

    /** Insert $values (plus the lookup keys) only when no row matches $keys. */
    private function once(string $table, array $keys, array $values): void
    {
        if (! DB::table($table)->where($keys)->exists()) {
            DB::table($table)->insert($keys + $values);
        }
    }
}
