<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class ClinicSubAdminSeeder extends Seeder
{
    public function run(AdministratorBootstrap $bootstrap): void
    {
        $bootstrap->run('clinic_sub_admin');
    }
}
