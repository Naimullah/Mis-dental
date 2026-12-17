<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientMedication;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PatientMedicationAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICATIONS,
        Permission::CREATE_PATIENT_MEDICATIONS, Permission::UPDATE_PATIENT_MEDICATIONS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function input(array $override = []): array
    {
        return $override + [
            'medication_name' => '  Test medication  ', 'dose_text' => 'Test dose', 'frequency_text' => 'Test schedule',
            'started_on' => '2026-01-05',
        ];
    }

    private function url(ClinicBranch $branch, int $patient, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/patients/{$patient}/medications{$suffix}";
    }

    private function visible(int $id): PatientMedication
    {
        return PatientMedication::findOrFail($id)->makeVisible(['medication_name', 'dose_text', 'frequency_text']);
    }

    public function test_create_update_and_named_actions_are_audited_without_clinical_text(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $medication = PatientMedication::sole();
        $this->assertSame('Test medication', $this->visible($medication->id)->medication_name);
        $this->assertSame($staff->id, (int) $medication->recorded_by);
        $id = $medication->id;

        $this->put("$url/$id", ['dose_text' => 'Corrected dose', 'frequency_text' => 'Corrected schedule'])->assertSessionHasNoErrors();
        $this->put("$url/$id", ['dose_text' => 'Corrected dose'])->assertSessionHasNoErrors();
        $this->patch("$url/$id/stop", ['ended_on' => '2026-02-01'])->assertSessionHasNoErrors();
        $this->put("$url/$id", ['ended_on' => '2026-02-15'])->assertSessionHasNoErrors();
        $this->assertSame('2026-02-15', PatientMedication::find($id)->ended_on->format('Y-m-d'));
        $this->patch("$url/$id/resume")->assertSessionHasNoErrors();
        $this->assertNull(PatientMedication::find($id)->ended_on);
        $this->patch("$url/$id/mark-entered-in-error")->assertSessionHasNoErrors();
        $this->assertSame('entered_in_error', PatientMedication::find($id)->status->value);

        $actions = AuditLog::where('entity_type', 'patient_medication')->orderBy('id')->pluck('action')->all();
        $this->assertSame([
            'patient_medication.created', 'patient_medication.updated', 'patient_medication.stopped',
            'patient_medication.updated', 'patient_medication.resumed', 'patient_medication.marked_entered_in_error',
        ], $actions);
        foreach (AuditLog::where('entity_type', 'patient_medication')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $text = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        foreach (['Test medication', 'Corrected', 'Test dose', 'Test schedule'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_the_name_is_never_rewritten_or_changed_and_wording_is_stored_as_entered(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input([
            'medication_name' => 'mIxEd Case ۱۲۳', 'dose_text' => '5 MG / ½ tablet', 'frequency_text' => 'دو بار در روز',
        ]))->assertSessionHasNoErrors();
        $id = PatientMedication::value('id');
        $stored = $this->visible($id);
        $this->assertSame(['mIxEd Case ۱۲۳', '5 MG / ½ tablet', 'دو بار در روز'], [$stored->medication_name, $stored->dose_text, $stored->frequency_text]);

        $this->from($url)->put("$url/$id", ['medication_name' => 'Renamed'])->assertSessionHasErrors('medication_name');
        $this->assertSame('mIxEd Case ۱۲۳', $this->visible($id)->medication_name);
    }

    public function test_invalid_state_changes_dates_and_edits_after_the_terminal_state_are_rejected(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input());
        $id = PatientMedication::value('id');

        $this->from($url)->patch("$url/$id/resume")->assertSessionHasErrors('status');
        $this->from($url)->patch("$url/$id/stop", [])->assertSessionHasErrors('ended_on');
        $this->from($url)->patch("$url/$id/stop", ['ended_on' => '2026-01-04'])->assertSessionHasErrors('ended_on');
        $this->from($url)->patch("$url/$id/stop", ['ended_on' => '2026-02-30'])->assertSessionHasErrors('ended_on');
        $this->from($url)->put("$url/$id", ['ended_on' => '2026-02-01'])->assertSessionHasErrors('ended_on');
        $this->from($url)->put("$url/$id", ['started_on' => '2026-01-06', 'dose_text' => 'x'])->assertSessionHasNoErrors();
        $this->patch("$url/$id/stop", ['ended_on' => '2026-02-01'])->assertSessionHasNoErrors();
        $this->from($url)->put("$url/$id", ['ended_on' => '2026-01-01'])->assertSessionHasErrors('ended_on');
        $this->from($url)->put("$url/$id", ['started_on' => '2026-03-01'])->assertSessionHasErrors('ended_on');
        $this->from($url)->patch("$url/$id/stop", ['ended_on' => '2026-02-02'])->assertSessionHasErrors('status');

        $this->patch("$url/$id/mark-entered-in-error")->assertSessionHasNoErrors();
        foreach (['resume', 'mark-entered-in-error'] as $action) {
            $this->from($url)->patch("$url/$id/$action")->assertSessionHasErrors('status');
        }
        $this->from($url)->patch("$url/$id/stop", ['ended_on' => '2026-03-01'])->assertSessionHasErrors('status');
        $this->from($url)->put("$url/$id", ['dose_text' => 'Changed'])->assertSessionHasErrors('status');
        $this->assertSame('x', $this->visible($id)->dose_text);
    }

    public function test_validation_rejects_bad_and_forbidden_fields(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff);
        foreach ([
            ['medication_name' => ''], ['medication_name' => str_repeat('a', 181)], ['dose_text' => ''], ['dose_text' => str_repeat('d', 501)],
            ['frequency_text' => ''], ['frequency_text' => str_repeat('f', 501)], ['started_on' => ''], ['started_on' => '05/01/2026'],
            ['started_on' => '2026-02-30'], ['started_on' => '2026-13-01'], ['ended_on' => '2026-02-01'],
        ] as $bad) {
            $this->from($url)->post($url, $this->input($bad))->assertSessionHasErrors();
        }
        foreach (['status' => 'stopped', 'recorded_by' => 9, 'clinic_id' => 9, 'patient_id' => 9, 'updated_by' => 9] as $field => $value) {
            $this->from($url)->post($url, $this->input([$field => $value]))->assertSessionHasErrors('request');
        }
        $this->assertDatabaseCount('patient_medications', 0);
        $this->post($url, $this->input())->assertSessionHasNoErrors();
        $id = PatientMedication::value('id');
        $this->from($url)->put("$url/$id", ['status' => 'stopped'])->assertSessionHasErrors('request');
        $this->assertSame('active', PatientMedication::find($id)->status->value);
    }

    public function test_default_deny_and_each_action_needs_its_own_permission(): void
    {
        [$owner, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($owner)->post($url, $this->input());
        $id = PatientMedication::value('id');
        $base = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICATIONS];

        $matrix = [
            'none' => [[Permission::VIEW_PATIENTS], ['get' => 403, 'post' => 403, 'put' => 403, 'stop' => 403]],
            'view only' => [$base, ['get' => 200, 'post' => 403, 'put' => 403, 'stop' => 403]],
            'no sensitive access' => [[Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_MEDICATIONS, Permission::CREATE_PATIENT_MEDICATIONS, Permission::UPDATE_PATIENT_MEDICATIONS], ['get' => 403, 'post' => 403, 'put' => 403, 'stop' => 403]],
            'no patient view' => [[Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICATIONS, Permission::CREATE_PATIENT_MEDICATIONS, Permission::UPDATE_PATIENT_MEDICATIONS], ['get' => 403, 'post' => 403, 'put' => 403, 'stop' => 403]],
            'create only' => [[...$base, Permission::CREATE_PATIENT_MEDICATIONS], ['get' => 200, 'post' => 303, 'put' => 403, 'stop' => 403]],
            'update only' => [[...$base, Permission::UPDATE_PATIENT_MEDICATIONS], ['get' => 200, 'post' => 403, 'put' => 303, 'stop' => 303]],
        ];
        foreach ($matrix as [$permissions, $expected]) {
            [$user] = $this->staffAt(50, $permissions, $branch->id);
            $this->actingAs($user);
            $this->getJson($url)->assertStatus($expected['get']);
            $this->post($url, $this->input(['medication_name' => 'Other']))->assertStatus($expected['post']);
            $this->put("$url/$id", ['dose_text' => 'Itch'])->assertStatus($expected['put']);
            $this->patch("$url/$id/stop", ['ended_on' => '2026-02-01'])->assertStatus($expected['stop']);
        }
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_another_clinic_cannot_read_link_or_change_rows(): void
    {
        [$staffA, $branchA, $patientA] = $this->scene(50);
        [$staffB, $branchB, $patientB] = $this->scene(51);
        $this->actingAs($staffA)->post($this->url($branchA, $patientA), $this->input());
        $id = PatientMedication::value('id');
        $this->actingAs($staffB)->post($this->url($branchB, $patientB), $this->input(['medication_name' => 'Other']));

        $this->actingAs($staffB);
        $this->getJson($this->url($branchA, $patientA))->assertForbidden();
        $this->getJson($this->url($branchB, $patientA))->assertNotFound();
        $this->post($this->url($branchB, $patientA), $this->input())->assertNotFound();
        $this->put($this->url($branchB, $patientB, "/$id"), ['dose_text' => 'X'])->assertNotFound();
        $this->patch($this->url($branchB, $patientB, "/$id/stop"), ['ended_on' => '2026-02-01'])->assertNotFound();
        $this->patch($this->url($branchB, $patientB, "/$id/mark-entered-in-error"))->assertNotFound();
        $this->put($this->url($branchA, $patientA, "/$id"), ['dose_text' => 'X'])->assertForbidden();

        $this->actingAs($staffA)->getJson($this->url($branchA, $patientA))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.medication_name', 'Test medication');
        $this->assertSame('Test dose', $this->visible($id)->dose_text);
        $this->assertDatabaseCount('patient_medications', 2);
    }

    public function test_listing_searches_filters_and_paginates_inside_one_patient(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff);
        foreach (range(1, 27) as $n) {
            $this->post($url, $this->input(['medication_name' => sprintf('Item %02d', $n)]));
        }
        $this->post($url, $this->input(['medication_name' => 'Pct 100%', 'dose_text' => 'Unique dose']));
        $this->patch($url.'/'.PatientMedication::query()->get()->first(fn ($m) => $this->visible($m->id)->medication_name === 'Item 01')->id.'/stop', ['ended_on' => '2026-02-01']);

        $this->getJson($url)->assertOk()->assertJsonPath('total', 28)->assertJsonCount(25, 'data');
        $this->getJson($url.'?page=2')->assertJsonCount(3, 'data')->assertJsonPath('data.2.status', 'stopped');
        $this->getJson($url.'?status=stopped')->assertJsonPath('total', 1);
        $this->getJson($url.'?q=100%25')->assertJsonPath('total', 1);
        $this->getJson($url.'?q=unique')->assertJsonPath('total', 1);
        $this->getJson($url.'?status=resolved')->assertUnprocessable();
        $this->getJson($url)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_closed_patients_and_failed_audit_leave_no_change(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff)->post($url, $this->input());
        $id = PatientMedication::value('id');

        DB::unprepared("CREATE TRIGGER fail_medication_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'patient_medication.stopped' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->withoutExceptionHandling()->patch("$url/$id/stop", ['ended_on' => '2026-02-01']);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame('active', PatientMedication::find($id)->status->value);
            $this->assertNull(PatientMedication::find($id)->ended_on);
        }
        DB::unprepared('DROP TRIGGER fail_medication_audit');

        DB::table('patients')->where('id', $patient)->update(['status' => 'deceased']);
        $this->withExceptionHandling()->from($url)->post($url, $this->input(['medication_name' => 'Other']))->assertSessionHasErrors('status');
        $this->assertDatabaseCount('patient_medications', 1);
    }

    public function test_the_workflow_page_renders_filters_and_hides_controls_without_permission(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $url = $this->url($branch, $patient);
        $this->actingAs($staff);
        foreach (range(1, 12) as $n) {
            $this->post($url, $this->input(['medication_name' => sprintf('Item %02d', $n)]));
        }
        $this->patch($url.'/'.PatientMedication::orderBy('id')->value('id').'/stop', ['ended_on' => '2026-02-01']);

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('clinic/patients/medications')
            ->where('canCreate', true)->where('canUpdate', true)
            ->has('medications.data', 10)->where('medications.total', 12)
            ->where('patient.id', $patient)->where('path', "/clinics/{$branch->clinic_id}/branches/{$branch->id}/patients/{$patient}")
            ->where('medications.data.0.status', 'active'));
        $this->get($url.'?pm_status=stopped')->assertInertia(fn ($page) => $page->where('medications.total', 1));
        $this->get($url.'?pm_q=ITEM 07')->assertInertia(fn ($page) => $page->where('medications.total', 1));
        $this->get($url.'?pm_sort=medication_name&pm_direction=desc')->assertInertia(fn ($page) => $page->where('medications.data.0.medication_name', 'Item 12'));
        $this->get($url.'?pm_page=2')->assertInertia(fn ($page) => $page->has('medications.data', 2));
        $this->get($url.'?pm_status=bogus')->assertSessionHasErrors('pm_status');

        [$reader] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICATIONS], $branch->id);
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('canCreate', false)->where('canUpdate', false));
        [$denied] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_MEDICATIONS], $branch->id);
        $this->actingAs($denied)->get($url)->assertForbidden();
        [$otherStaff, $otherBranch] = $this->scene(51);
        $this->actingAs($otherStaff)->get($this->url($otherBranch, $patient))->assertNotFound();

        DB::table('patients')->where('id', $patient)->update(['status' => 'deceased']);
        $this->actingAs($staff)->get($url)->assertInertia(fn ($page) => $page->where('canCreate', false)->where('canUpdate', false));
    }

    /** @return array{0: User, 1: ClinicBranch, 2: int} */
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
            'code' => 'medication_'.$staff->id, 'name' => 'Medication staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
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
