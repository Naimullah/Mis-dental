<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Patients\PatientMedicalCondition;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Patients\PatientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PatientMedicalConditionTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICAL_CONDITIONS, Permission::CREATE_PATIENT_MEDICAL_CONDITIONS, Permission::UPDATE_PATIENT_MEDICAL_CONDITIONS];

    public function test_schema_replays_and_protects_recorded_conditions(): void
    {
        $migration = require database_path('migrations/patients/2026_12_16_020000_create_patient_medical_conditions_table.php');
        $migration->down();
        $migration->up();
        [$user, $branch, $id] = $this->scene(50);
        $condition = MedicalCondition::factory()->create(['is_active' => true]);
        $this->actingAs($user)->postJson("/clinics/50/branches/$branch->id/patients/$id/medical-conditions", [
            'condition_id' => $condition->id, 'onset_on' => '2025-01-01',
        ])->assertRedirect();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Patient medical conditions are retained.');
        $migration->down();
    }

    public function test_profile_lifecycle_duplicate_and_confidential_audit(): void
    {
        [$user,$branch,$id] = $this->scene(50);
        $profile = "/clinics/50/branches/$branch->id/patients/$id";
        $url = $profile.'/medical-conditions';
        $condition = MedicalCondition::factory()->create(['is_active' => true]);
        $data = ['condition_id' => $condition->id, 'onset_on' => '2025-01-01', 'notes' => 'Clinical fixture'];
        $this->actingAs($user)->postJson($url, $data)->assertRedirect();
        $row = PatientMedicalCondition::sole();
        $this->postJson($url, $data)->assertUnprocessable();
        $this->withoutVite()->get($profile)->assertOk()->assertInertia(fn ($p) => $p->where('medicalHistory.rows.0.notes', 'Clinical fixture')->where('medicalHistory.canUpdate', true));
        $this->putJson("$url/$row->id", ['status' => 'resolved', 'resolved_on' => '2024-12-31'])->assertUnprocessable();
        $this->putJson("$url/$row->id", ['status' => 'resolved', 'resolved_on' => '2025-01-03'])->assertRedirect();
        $this->assertSame('resolved', $row->refresh()->status);
        $this->putJson("$url/$row->id", ['status' => 'active'])->assertRedirect();
        $this->putJson("$url/$row->id", ['status' => 'entered_in_error'])->assertRedirect();
        $this->putJson("$url/$row->id", ['status' => 'active'])->assertUnprocessable();
        $this->assertSame(4, DB::table('audit_logs')->where('entity_type', 'patient_medical_condition')->count());
        $this->assertStringNotContainsString('Clinical fixture', json_encode(DB::table('audit_log_changes')->get()));
    }

    public function test_sensitive_permission_required_and_tenant_isolation(): void
    {
        [$user,$branch,$id] = $this->scene(50);
        [$other,$foreign] = $this->scene(51);
        [$limited] = $this->staffAt(50, array_diff(self::ALL, [Permission::VIEW_SENSITIVE_PATIENT_DATA]), $branch->id);
        $profile = "/clinics/50/branches/$branch->id/patients/$id";
        $url = $profile.'/medical-conditions';
        $data = ['condition_id' => MedicalCondition::factory()->create(['is_active' => true])->id, 'onset_on' => '2025-01-01'];
        $this->actingAs($limited)->postJson($url, $data)->assertForbidden();
        $this->withoutVite()->get($profile)->assertInertia(fn ($p) => $p->where('medicalHistory', null));
        $this->actingAs($user)->postJson($url, $data + ['clinic_id' => 51])->assertUnprocessable();
        $this->actingAs($other)->postJson("/clinics/51/branches/$foreign->id/patients/$id/medical-conditions", $data)->assertNotFound();
        $this->assertDatabaseCount('patient_medical_conditions', 0);
    }

    private function scene(int $clinic): array
    {
        [$staff, $branch] = $this->staffAt($clinic, [...self::ALL, Permission::CREATE_PATIENTS, Permission::UPDATE_PATIENTS]);
        $patient = app(PatientService::class)->register($staff, $branch, [
            'first_name' => 'Synthetic', 'last_name' => 'Example', 'birth_date_precision' => 'unknown',
        ])['patient']->id;

        return [$staff, $branch, $patient];
    }

    /**
     * @param  list<string>|null  $permissions
     * @return array{0: User, 1: ClinicBranch}
     */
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
            'code' => 'condition_'.$staff->id, 'name' => 'Condition staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
        ]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id,
        ]);

        return [$staff, ClinicBranch::query()->findOrFail($branch)];
    }
}
