<?php

namespace Tests\Feature;

use App\Enums\PatientStatus;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PatientServiceTest extends TestCase
{
    use RefreshDatabase;

    private const INPUT = [
        'first_name' => 'Synthetic',
        'last_name' => 'Example',
        'birth_date' => '1990-02-01',
        'birth_date_precision' => 'month',
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_patient_write_and_lifecycle_audit_signatures_exclude_demographic_values(): void
    {
        [$staff, $branch] = $this->staffAt(50);
        $service = app(PatientService::class);
        ['patient' => $patient] = $service->register($staff, $branch, self::INPUT);

        $this->assertSame('PT-000001', $patient->patient_no);
        $this->assertSame($staff->id, $patient->created_by);
        $this->assertSame($branch->id, $patient->registered_at_branch_id);
        $this->assertSame('Revised', $service->update($staff, $branch, $patient->id, ['first_name' => 'Revised'])->first_name);
        $service->update($staff, $branch, $patient->id, ['first_name' => 'Revised']);
        $service->deactivate($staff, $branch, $patient->id);
        $service->reactivate($staff, $branch, $patient->id);
        $service->markDeceased($staff, $branch, $patient->id);
        $this->assertSame(PatientStatus::Deceased, $patient->refresh()->status);
        try {
            $service->reactivate($staff, $branch, $patient->id);
            $this->fail('A deceased patient was reactivated.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $audit = app(AuditTrail::class);
        $logs = AuditLog::query()->where('entity_type', 'patient')->get();
        $this->assertEqualsCanonicalizing([
            'patient.registered', 'patient.updated', 'patient.deactivated', 'patient.reactivated', 'patient.marked_deceased',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($staff->id, $log->actor_id);
            $this->assertTrue($audit->verify($log));
        }
        $changes = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        $this->assertCount(14, $changes);
        foreach ($changes as $change) {
            $this->assertTrue($audit->verifyChange((array) $change));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'first_name', 'old_value' => null, 'new_value' => 'changed']);
        foreach (['Synthetic', 'Example', 'Revised', '1990-02-01', 'month'] as $value) {
            $this->assertStringNotContainsString($value, $changes->toJson());
        }
    }

    public function test_wrong_branch_and_missing_permission_cannot_change_a_patient(): void
    {
        [$staff, $branch] = $this->staffAt(50);
        [$otherStaff, $otherBranch] = $this->staffAt(51);
        $sameClinicBranch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second test branch',
        ]);
        [$otherBranchStaff, $secondBranch] = $this->staffAt(50, existingBranch: $sameClinicBranch);
        $service = app(PatientService::class);
        ['patient' => $patient] = $service->register($staff, $branch, self::INPUT);
        try {
            $service->update($otherStaff, $otherBranch, $patient->id, ['first_name' => 'Denied']);
            $this->fail('A different clinic could update a patient.');
        } catch (ModelNotFoundException) {
            $this->assertSame('Synthetic', $patient->refresh()->first_name);
        }
        try {
            $service->register($otherStaff, $branch, self::INPUT);
            $this->fail('A user without this branch grant could register a patient.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        try {
            $service->update($otherBranchStaff, $secondBranch, $patient->id, ['first_name' => 'Denied']);
            $this->fail('A different branch in the same clinic could update a patient.');
        } catch (ModelNotFoundException) {
            $this->assertSame('Synthetic', $patient->refresh()->first_name);
        }
        $this->assertDatabaseCount('patients', 1);
        $this->assertDatabaseCount('patient_number_sequences', 1);
        $second = $service->register($otherBranchStaff, $secondBranch, self::INPUT);
        $this->assertFalse($second['likelyDuplicate']);
        $this->assertSame('PT-000002', $second['patient']->patient_no);
    }

    public function test_audit_failure_rolls_back_patient_and_number_allocation(): void
    {
        [$staff, $branch] = $this->staffAt(50);
        $service = app(PatientService::class);
        $key = config('audit.key');
        $appKey = config('app.key');
        config(['audit.key' => '', 'app.key' => '']);
        try {
            $service->register($staff, $branch, self::INPUT);
            $this->fail('The patient committed without a signed audit event.');
        } catch (RuntimeException $exception) {
            $this->assertSame('An audit signing key is required.', $exception->getMessage());
        } finally {
            config(['audit.key' => $key, 'app.key' => $appKey]);
        }
        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('patient_number_sequences', 0);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'patient']);
        $this->assertSame('PT-000001', $service->register($staff, $branch, self::INPUT)['patient']->patient_no);
    }

    public function test_patient_http_workflow_warns_without_merging_and_scopes_registry_and_routes(): void
    {
        $this->withoutVite();
        [$staff, $branch] = $this->staffAt(50);
        [$other, $otherBranch] = $this->staffAt(51);
        $base = "/clinics/50/branches/{$branch->id}/patients";
        $otherBase = "/clinics/51/branches/{$otherBranch->id}/patients";
        $input = [...self::INPUT, 'first_name' => 'Émile'];
        $this->actingAs($staff)->get($base.'/register')->assertInertia(fn (Assert $page) => $page
            ->component('clinic/patients/editor')->where('patient', null));
        $this->get('/patient-registry')->assertRedirect($base);
        $this->from($base.'/register')->post($base, [...$input, 'last_name' => ''])->assertSessionHasErrors('last_name');
        $this->assertFalse(session()->has('_old_input.first_name'));
        $this->post($base, $input)->assertRedirect();
        $first = DB::table('patients')->where('clinic_id', 50)->sole();
        $this->post($base, [...$input, 'first_name' => 'émile'])->assertRedirect()
            ->assertInertiaFlash('toast.type', 'warning');
        $this->assertDatabaseCount('patients', 2);
        $this->get($base.'?'.http_build_query(['q' => 'ÉMILE', 'sort' => 'patient_no', 'direction' => 'asc', 'status' => 'active']))
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertInertia(fn (Assert $page) => $page->has('patients.data', 2)
                ->where('patients.data.0.patient_no', 'PT-000001')
                ->missing('patients.data.0.birth_date'));
        $url = $base.'/'.$first->id;
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('patient.birth_date', '1990-02-01'));
        $this->get($url.'/edit')->assertInertia(fn (Assert $page) => $page->where('patient.first_name', 'Émile'));
        $this->put($url, ['last_name' => 'Revised'])->assertRedirect($url);
        $this->patch($url.'/deactivate')->assertRedirect($url);
        $this->patch($url.'/mark-deceased')->assertRedirect($url);
        $this->patchJson($url.'/reactivate')->assertUnprocessable();
        $this->get($url.'/edit')->assertForbidden();
        $this->get($otherBase)->assertForbidden();
        $this->actingAs($other)->get($otherBase.'/'.$first->id)->assertNotFound();
        $this->get("/clinics/50/branches/{$otherBranch->id}/patients")->assertNotFound();
    }

    public function test_registry_paginates_with_stable_filters(): void
    {
        $this->withoutVite();
        [$staff, $branch] = $this->staffAt(50);
        $service = app(PatientService::class);
        foreach (range(1, 21) as $index) {
            $service->register($staff, $branch, [...self::INPUT, 'first_name' => 'Fixture '.$index]);
        }
        $base = "/clinics/50/branches/{$branch->id}/patients";
        $this->actingAs($staff)->get($base.'?q=Fixture&status=active&sort=patient_no&direction=asc&page=2')
            ->assertInertia(fn (Assert $page) => $page->has('patients.data', 1)
                ->where('patients.current_page', 2)
                ->where('patients.data.0.patient_no', 'PT-000021')
                ->where('patients.prev_page_url', url($base).'?q=Fixture&status=active&sort=patient_no&direction=asc&page=1'));
    }

    public function test_sqlite_registry_search_normalizes_names_and_treats_wildcards_as_text(): void
    {
        $this->withoutVite();
        [$staff, $branch] = $this->staffAt(50);
        $service = app(PatientService::class);
        $service->register($staff, $branch, [...self::INPUT, 'first_name' => "E\u{0301}mile   A%_!"]);
        $service->register($staff, $branch, [...self::INPUT, 'first_name' => 'Emile AB']);
        $base = "/clinics/50/branches/{$branch->id}/patients";

        foreach (["\u{00C9}MILE a%_!", '%', '_', '!'] as $search) {
            $this->actingAs($staff)->get($base.'?'.http_build_query(['q' => $search]))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('patients.data', 1)
                    ->where('patients.data.0.patient_no', 'PT-000001'));
        }
    }

    public function test_registry_only_grant_redacts_names_and_disables_demographic_search(): void
    {
        $this->withoutVite();
        [$staff, $branch] = $this->staffAt(50);
        ['patient' => $patient] = app(PatientService::class)->register($staff, $branch, self::INPUT);
        [$viewer] = $this->staffAt(50, [Permission::VIEW_PATIENTS], $branch->id);
        $base = "/clinics/50/branches/{$branch->id}/patients";
        $profile = $base.'/'.$patient->id;
        $this->actingAs($viewer)->get($base.'?q=Synthetic')->assertInertia(fn (Assert $page) => $page
            ->has('patients.data', 0));
        $this->get($base.'?q=PT-000001')->assertInertia(fn (Assert $page) => $page
            ->has('patients.data', 1)->missing('patients.data.0.first_name'));
        $this->get($profile)->assertInertia(fn (Assert $page) => $page
            ->missing('patient.first_name')->missing('patient.birth_date')->where('canViewSensitive', false));
        $this->get($base.'/register')->assertForbidden();
        $this->putJson($profile, ['last_name' => 'Forbidden'])->assertForbidden();
        $this->patchJson($profile.'/mark-deceased')->assertForbidden();
        $this->deleteJson($profile)->assertMethodNotAllowed();

        $unassigned = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($unassigned)->withSession(['locale' => 'ps-AF'])->get('/patient-registry')
            ->assertForbidden()->assertInertia(fn (Assert $page) => $page
                ->component('errors/forbidden')->where('locale', 'ps-AF')->where('direction', 'rtl'));
    }

    /** @return array{User, ClinicBranch} */
    private function staffAt(int $clinic, ?array $permissions = null, ?int $existingBranch = null): array
    {
        $this->ensureClinic($clinic);
        $branch = $existingBranch ?? DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'TEST', 'name' => 'Test branch']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch, 'user_id' => $staff->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'patient_staff_'.$staff->id, 'name' => 'Patient staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
        ]);
        foreach ($permissions ?? [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::CREATE_PATIENTS, Permission::UPDATE_PATIENTS] as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id,
        ]);

        return [$staff, ClinicBranch::query()->findOrFail($branch)];
    }
}
