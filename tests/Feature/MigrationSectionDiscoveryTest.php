<?php

namespace Tests\Feature;

use Tests\TestCase;

class MigrationSectionDiscoveryTest extends TestCase
{
    public function test_artisan_discovers_migrations_in_domain_sections(): void
    {
        $paths = array_map('realpath', app('migrator')->paths());

        foreach ([
            'access', 'appointments', 'clinics', 'consents', 'content', 'core',
            'dental', 'patients', 'reference-data', 'rooms', 'services',
            'staff', 'subscriptions', 'users',
        ] as $section) {
            $this->assertContains(realpath(database_path("migrations/{$section}")), $paths);
        }
    }
}
