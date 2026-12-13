<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class PlatformAdminSeeder extends Seeder
{
    public function run(AdministratorBootstrap $bootstrap): void
    {
        $bootstrap->run('platform_admin');
    }
}
