<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientAllergy;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PatientAllergyAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_ALLERGIES,
        Permission::CREATE_PATIENT_ALLERGIES, Permission::UPDATE_PATIENT_ALLERGIES,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function input(array $override = []): array
    {
        return $override + ['substance_name' => '  Penicillin  ', 'reaction' => 'Rash', 'severity' => 'moderate'];
    }

    private function url(ClinicBranch $branch, int $patient, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/patients/{$patient}/allergies{$suffix}";
    }

    public function test_create_update_and_named_actions_are_audited_without_clinical_text(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $allergy = PatientAllergy::sole()->makeVisible(['substance_name', 'reaction']);
        $this->assertSame('Penicillin', $allergy->substance_name);
        $this->assertSame($staff->id, (int) $allergy->getAttribute('created_by'));
        $id = $allergy->id;

        $this->put("$url/$id", ['reaction' => 'Hives', 'severity' => 'severe'])->assertSessionHasNoErrors();
        $this->put("$url/$id", ['reaction' => 'Hives'])->assertSessionHasNoErrors();
        $this->patch("$url/$id/review")->assertSessionHasNoErrors();
        $this->assertNotNull(PatientAllergy::find($id)->reviewed_at);
        $this->patch("$url/$id/deactivate")->assertSessionHasNoErrors();
        $this->patch("$url/$id/review")->assertSessionHasErrors('status');
        $this->patch("$url/$id/activate")->assertSessionHasNoErrors();
        $this->patch("$url/$id/mark-entered-in-error")->assertSessionHasNoErrors();
        $this->assertSame('entered_in_error', PatientAllergy::find($id)->status->value);

        $actions = AuditLog::where('entity_type', 'patient_allergy')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['patient_allergy.created', 'patient_allergy.updated', 'patient_allergy.reviewed',
            'patient_allergy.deactivated', 'patient_allergy.activated', 'patient_allergy.marked_entered_in_error'], $actions);
        foreach (AuditLog::where('entity_type', 'patient_allergy')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $text = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        foreach (['Penicillin', 'Hives', 'Rash'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_invalid_state_changes_and_edits_after_the_terminal_state_are_rejected(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input());
        $id = PatientAllergy::value('id');

        $this->from($url)->patch("$url/$id/activate")->assertSessionHasErrors('status');
        $this->patch("$url/$id/mark-entered-in-error")->assertSessionHasNoErrors();
        foreach (['activate', 'deactivate', 'mark-entered-in-error', 'review'] as $action) {
            $this->from($url)->patch("$url/$id/$action")->assertSessionHasErrors('status');
        }
        $this->from($url)->put("$url/$id", ['reaction' => 'Changed'])->assertSessionHasErrors('status');
        $this->assertSame('Rash', PatientAllergy::find($id)->makeVisible('reaction')->reaction);
    }

    public function test_validation_rejects_bad_and_forbidden_fields(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff);
        foreach ([
            ['substance_name' => ''], ['substance_name' => str_repeat('a', 181)], ['reaction' => ''],
            ['reaction' => str_repeat('r', 161)], ['severity' => 'life_threatening'], ['severity' => ''],
        ] as $bad) {
            $this->from($url)->post($url, $this->input($bad))->assertSessionHasErrors();
        }
        foreach (['status' => 'inactive', 'reviewed_at' => '2026-01-01', 'clinic_id' => 9, 'patient_id' => 9, 'created_by' => 9] as $field => $value) {
            $this->from($url)->post($url, $this->input([$field => $value]))->assertSessionHasErrors('request');
        }
        $this->assertDatabaseCount('patient_allergies', 0);
        $this->post($url, $this->input())->assertSessionHasNoErrors();
        $id = PatientAllergy::value('id');
        $this->from($url)->put("$url/$id", ['status' => 'inactive'])->assertSessionHasErrors('request');
        $this->assertSame('active', PatientAllergy::find($id)->status->value);
    }

    public function test_default_deny_and_each_action_needs_its_own_permission(): void
    {
        [$owner, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($owner)->post($url, $this->input());
        $id = PatientAllergy::value('id');

        $matrix = [
            'none' => [[Permission::VIEW_PATIENTS], ['get' => 403, 'post' => 403, 'put' => 403, 'review' => 403]],
            'allergy view only' => [[Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_ALLERGIES], ['get' => 200, 'post' => 403, 'put' => 403, 'review' => 403]],
            'no patient view' => [[Permission::VIEW_PATIENT_ALLERGIES, Permission::CREATE_PATIENT_ALLERGIES, Permission::UPDATE_PATIENT_ALLERGIES], ['get' => 403, 'post' => 403, 'put' => 403, 'review' => 403]],
            'create only' => [[Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_ALLERGIES, Permission::CREATE_PATIENT_ALLERGIES], ['get' => 200, 'post' => 303, 'put' => 403, 'review' => 403]],
            'update only' => [[Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_ALLERGIES, Permission::UPDATE_PATIENT_ALLERGIES], ['get' => 200, 'post' => 403, 'put' => 303, 'review' => 303]],
        ];
        foreach ($matrix as $name => [$permissions, $expected]) {
            [$user] = $this->staffAt(50, $permissions, $branch->id);
            $this->actingAs($user);
            $this->getJson($url)->assertStatus($expected['get']);
            $this->post($url, $this->input(['substance_name' => 'Latex']))->assertStatus($expected['post']);
            $this->put("$url/$id", ['reaction' => 'Itch'])->assertStatus($expected['put']);
            $this->patch("$url/$id/review")->assertStatus($expected['review']);
        }
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_another_clinic_cannot_read_link_or_change_rows(): void
    {
        [$staffA, $branchA, $patientA] = $this->scene(50);
        [$staffB, $branchB, $patientB] = $this->scene(51);
        $this->actingAs($staffA)->post($this->url($branchA, $patientA), $this->input());
        $id = PatientAllergy::value('id');
        $this->actingAs($staffB)->post($this->url($branchB, $patientB), $this->input(['substance_name' => 'Latex']));

        // Clinic B's staff cannot reach clinic A's patient or allergy, by either clinic's URL.
        $this->actingAs($staffB);
        $this->getJson($this->url($branchA, $patientA))->assertForbidden();
        $this->getJson($this->url($branchB, $patientA))->assertNotFound();
        $this->post($this->url($branchB, $patientA), $this->input())->assertNotFound();
        $this->put($this->url($branchB, $patientB, "/$id"), ['reaction' => 'X'])->assertNotFound();
        $this->patch($this->url($branchB, $patientB, "/$id/deactivate"))->assertNotFound();
        $this->put($this->url($branchA, $patientA, "/$id"), ['reaction' => 'X'])->assertForbidden();

        $this->actingAs($staffA)->getJson($this->url($branchA, $patientA))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.substance_name', 'Penicillin');
        $this->assertSame('Rash', PatientAllergy::find($id)->makeVisible('reaction')->reaction);
        $this->assertDatabaseCount('patient_allergies', 2);
        $this->assertSame(0, PatientAllergy::where('clinic_id', 50)->where('patient_id', $patientB)->count());
    }

    public function test_listing_searches_filters_and_paginates_inside_one_patient(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff);
        foreach (range(1, 27) as $n) {
            $this->post($url, $this->input(['substance_name' => sprintf('Substance %02d', $n), 'reaction' => 'Rash']));
        }
        $this->post($url, $this->input(['substance_name' => 'Latex 100%', 'reaction' => 'Itch']));
        $this->patch($url.'/'.PatientAllergy::query()->where('substance_name', 'Substance 01')->value('id').'/deactivate');

        $this->getJson($url)->assertOk()->assertJsonPath('total', 28)->assertJsonCount(25, 'data');
        $this->getJson($url.'?page=2')->assertJsonCount(3, 'data')->assertJsonPath('data.2.status', 'inactive');
        $this->getJson($url.'?status=inactive')->assertJsonPath('total', 1);
        $this->getJson($url.'?q=100%25')->assertJsonPath('total', 1);
        $this->getJson($url.'?q=itch')->assertJsonPath('total', 1);
        $this->getJson($url.'?status=resolved')->assertUnprocessable();
        $this->getJson($url)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_profile_page_passes_allergies_with_filters_and_abilities(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff);
        $this->post($url, $this->input(['substance_name' => 'پنسلین', 'reaction' => 'خارش']));
        $this->post($url, $this->input(['substance_name' => 'Latex', 'severity' => 'severe']));

        $this->get($profile)->assertInertia(fn ($page) => $page->component('clinic/patients/show')
            ->where('canViewAllergies', true)->where('canCreateAllergies', true)->where('canUpdateAllergies', true)
            ->has('patientAllergies.data', 2));
        $this->get("$profile?pa_q=".urlencode('پنس'))->assertInertia(fn ($page) => $page
            ->has('patientAllergies.data', 1)->where('patientAllergies.data.0.reaction', 'خارش')
            ->where('patientAllergyFilters.pa_q', 'پنس'));
        $this->get("$profile?pa_severity=severe&pa_sort=substance_name&pa_direction=desc")->assertInertia(fn ($page) => $page
            ->has('patientAllergies.data', 1)->where('patientAllergies.data.0.substance_name', 'Latex'));
        $this->get("$profile?pa_status=resolved")->assertSessionHasErrors('pa_status');

        [$reader] = $this->staffAt(50, [Permission::VIEW_PATIENTS], $branch->id);
        $this->actingAs($reader)->get($profile)->assertInertia(fn ($page) => $page
            ->where('canViewAllergies', false)->where('canCreateAllergies', false)->missing('patientAllergies'));
    }

    public function test_closed_patients_and_failed_audit_leave_no_change(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input());
        $id = PatientAllergy::value('id');

        DB::unprepared("CREATE TRIGGER fail_allergy_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'patient_allergy.deactivated' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->withoutExceptionHandling()->patch("$url/$id/deactivate");
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame('active', PatientAllergy::find($id)->status->value);
        }
        DB::unprepared('DROP TRIGGER fail_allergy_audit');

        DB::table('patients')->where('id', $patient)->update(['status' => 'deceased']);
        $this->withExceptionHandling()->from($url)->post($url, $this->input(['substance_name' => 'Latex']))->assertSessionHasErrors('status');
        $this->assertDatabaseCount('patient_allergies', 1);
    }

    /** @return array{0: User, 1: ClinicBranch, 2: int} */
    private function scene(int $clinic): array
    {
        [$staff, $branch] = $this->staffAt($clinic, [...self::ALL, Permission::CREATE_PATIENTS, Permission::UPDATE_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA]);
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
            'code' => 'allergy_'.$staff->id, 'name' => 'Allergy staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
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
