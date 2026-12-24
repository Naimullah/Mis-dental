<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Database\Seeders\Diagnoses\DemoDiagnosisAccessSeeder;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiagnosisDemoAccessSeederTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function run75(): void
    {
        app()->call([app(DemoDiagnosisAccessSeeder::class), 'run']);
    }

    /** @return array<string, int> */
    private function demo(): array
    {
        $this->seed(DiagnosisCodeSeeder::class);
        $f = $this->fixture(41, true);
        DB::table('clinics')->where('id', 41)->update(['code' => 'DEMO-KABUL']);
        $user = User::factory()->create(['scope' => 'clinic', 'username' => 'kabul_dentist']);
        DB::table('user_branch_memberships')->insert(['clinic_id' => 41, 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        foreach (['clinic.patients.view', 'clinic.examinations.view', 'clinic.dental_findings.view', 'clinic.diagnoses.view', 'clinic.diagnoses.create',
            'clinic.diagnoses.confirm', 'clinic.diagnoses.resolve', 'clinic.diagnoses.void'] as $code) {
            Permission::factory()->create(['code' => $code]);
        }

        return $f + ['login' => $user->id];
    }

    public function test_seeder_links_the_dentist_grants_the_role_and_lets_the_demo_login_record_a_diagnosis(): void
    {
        $f = $this->demo();
        $reviewed = DB::table('diagnosis_codes')->whereIn('code', ['DENTAL_CARIES', 'PULPITIS', 'GINGIVITIS'])->pluck('english_name', 'code')->all();
        config(['diagnosis-codes.reviewed_labels' => $reviewed]);
        $this->run75();
        $this->run75();

        $this->assertSame($f['login'], (int) DB::table('employees')->where('clinic_id', 41)->where('employee_no', 'E-1')->value('user_id'));
        $this->assertSame(1, DB::table('roles')->where('code', 'demo_diagnosing_dentist')->count());
        $this->assertSame(0, (int) DB::table('roles')->where('code', 'demo_diagnosing_dentist')->value('is_system'));
        $this->assertSame(8, DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->where('r.code', 'demo_diagnosing_dentist')->count());
        $this->assertSame(1, DB::table('user_branch_roles')->count());
        $this->assertSame(3, DB::table('diagnosis_codes')->where('is_active', 1)->count());
        foreach (['dentist_linked', 'role_created', 'role_assigned', 'codes_activated'] as $event) {
            $this->assertSame(1, AuditLog::where('action', 'demo.diagnosis_access.'.$event)->count(), $event);
        }
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'demo.diagnosis_access.%')->pluck('source')->unique()->values()->all());

        $url = "/clinics/41/branches/{$f['branch']}/diagnoses";
        $this->actingAs(User::findOrFail($f['login']));
        $this->getJson("$url/options")->assertOk()->assertJsonCount(1, 'dentists')->assertJsonCount(3, 'codes');
        $this->postJson($url, ['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'diagnosis_code' => 'GINGIVITIS',
            'diagnosis_text' => 'Demo text'])->assertCreated();
    }

    public function test_codes_stay_inactive_without_the_demo_review_flag_and_other_data_is_not_overwritten(): void
    {
        $f = $this->demo();
        config(['diagnosis-codes.reviewed_labels' => []]);
        $this->run75();
        $this->assertSame(0, DB::table('diagnosis_codes')->where('is_active', 1)->count());
        $this->assertSame(0, AuditLog::where('action', 'demo.diagnosis_access.codes_activated')->count());

        // A mismatching label is never treated as reviewed.
        config(['diagnosis-codes.reviewed_labels' => ['PULPITIS' => 'Something else']]);
        $this->run75();
        $this->assertSame(0, DB::table('diagnosis_codes')->where('is_active', 1)->count());

        // The demo dentist employee already linked to another login is refused, not taken over.
        $other = User::factory()->create(['scope' => 'clinic']);
        DB::table('employees')->where('clinic_id', 41)->where('employee_no', 'E-1')->update(['user_id' => $other->id]);
        $this->expectExceptionMessage('already linked to another login');
        $this->run75();
    }

    public function test_seeder_skips_without_demo_data_and_refuses_outside_local_and_testing(): void
    {
        $this->run75();
        $this->assertSame(0, DB::table('roles')->where('code', 'demo_diagnosing_dentist')->count());

        $this->app['env'] = 'production';
        $this->expectExceptionMessage('local or testing');
        $this->run75();
    }
}
