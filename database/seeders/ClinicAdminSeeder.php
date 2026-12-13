<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class ClinicAdminSeeder extends Seeder
{
    public function run(AdministratorBootstrap $bootstrap): void
    {
        $created = $bootstrap->run('clinic_admin');
        $this->command?->info($created
            ? 'Clinic Super Administrator created with its primary main-branch membership.'
            : 'Clinic Super Administrator already provisioned. No changes made.');
    }
}
