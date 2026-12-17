<?php

namespace Database\Seeders;

use Database\Seeders\Access\ClinicRolePermissionSeeder;
use Database\Seeders\Access\DemoRoleUsersSeeder;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\Clinics\ClinicStructureSeeder;
use Database\Seeders\Content\DemoClinicContentSeeder;
use Database\Seeders\Content\PlatformContentSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\DocumentNumberingPolicies\DemoDocumentNumberingPolicySeeder;
use Database\Seeders\Patients\DemoPatientMedicationSeeder;
use Database\Seeders\Patients\DemoPatientSeeder;
use Database\Seeders\Reference\ReferenceDataSeeder;
use Database\Seeders\Services\ServiceCatalogSeeder;
use Database\Seeders\Staff\StaffSeeder;
use Database\Seeders\Subscriptions\SubscriptionSeeder;
use Illuminate\Database\Seeder;

/**
 * Everything from steps 1-7 plus role grants and per-role demo logins, in dependency order. Local/testing demo data.
 * Prerequisite: php artisan permissions:sync --apply and roles:sync --apply, a platform_admin user,
 * ROLE_PERMISSION_OWNER_ID and SEED_DEMO_USERS_PASSWORD in .env.
 * Run with: php artisan db:seed --class="Database\Seeders\DemoDataSeeder"
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            ServiceCatalogSeeder::class,
            ClinicStructureSeeder::class,
            SubscriptionSeeder::class,
            DemoClinicRoomSeeder::class,
            StaffSeeder::class,
            DemoDentistScheduleSeeder::class,
            DemoPatientSeeder::class,
            DemoAppointmentSeeder::class,
            DemoDocumentNumberingPolicySeeder::class,
            DemoPatientMedicationSeeder::class,
            PlatformContentSeeder::class,
            DemoClinicContentSeeder::class,
            ClinicRolePermissionSeeder::class,
            DemoRoleUsersSeeder::class,
        ]);
    }
}
