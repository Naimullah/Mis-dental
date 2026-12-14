<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiagnoseClinicBranchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reports_missing_branches_and_main_branches_without_writing(): void
    {
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->ensureClinic(52);
        DB::table('clinic_branches')->insert([
            ['clinic_id' => 51, 'code' => 'ONE', 'name' => 'One', 'is_main_branch' => false],
            ['clinic_id' => 52, 'code' => 'MAIN', 'name' => 'Main', 'is_main_branch' => true],
        ]);

        $this->artisan('clinics:diagnose-branches')
            ->expectsOutputToContain('No branches')->expectsOutputToContain('No main branch')
            ->expectsOutput('2 affected clinic(s). No records changed.')->assertSuccessful();
        $this->assertDatabaseCount('clinic_branches', 2);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
