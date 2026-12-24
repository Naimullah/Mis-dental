<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Examinations\Examination;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiagnosisAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_DIAGNOSES, Permission::CREATE_DIAGNOSES, Permission::CONFIRM_DIAGNOSES,
        Permission::RESOLVE_DIAGNOSES, Permission::VOID_DIAGNOSES];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DiagnosisCodeSeeder::class);
        $this->seed(LocaleSeeder::class);
        // Seeded codes are inactive until clinically reviewed: review and activate two of them for these tests.
        $reviewed = DB::table('diagnosis_codes')->whereIn('code', ['DENTAL_CARIES', 'PULPITIS'])->pluck('english_name', 'code')->all();
        config(['diagnosis-codes.reviewed_labels' => $reviewed]);
        DB::table('diagnosis_codes')->whereIn('code', array_keys($reviewed))->update(['is_active' => 1]);
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, bool $dentist = false, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'dx_'.$user->id, 'name' => 'Diagnosis staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        if ($dentist) {
            DB::table('employees')->where('clinic_id', $f['clinic'])->where('employee_no', 'E-1')->update(['user_id' => $user->id]);
        }

        return $user;
    }

    /** @param array<string, int> $f */
    private function url(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/diagnoses";
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $f, array $override = []): array
    {
        return $override + ['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'tooth_id' => $this->tooth('16'), 'diagnosis_code' => 'DENTAL_CARIES',
            'diagnosis_text' => "متن محرمانه\nPrivate diagnosis text"];
    }

    /** @param array<string, int> $f */
    private function examination(array $f, ?int $patient = null): Examination
    {
        return Examination::factory()->forBranch($f['clinic'], $f['branch'])
            ->state(['patient_id' => $patient ?? $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user']])->create();
    }

    public function test_create_confirm_resolve_void_are_audited_with_history_and_without_code_or_text(): void
    {
        $f = $this->fixture(51);
        $exam = $this->examination($f);
        $url = $this->url($f);
        $data = $this->data($f, ['examination_id' => $exam->id, 'authored_locale_code' => 'fa-AF']);

        $this->actingAs($this->staff($f, true))->postJson($url, $data)->assertCreated()->assertJsonPath('status', 'provisional')
            ->assertJsonMissingPath('diagnosis_text')->assertJsonMissingPath('diagnosis_code');
        $row = Diagnosis::sole();
        $this->assertSame([$f['clinic'], $f['branch'], $f['patient'], $f['dentist'], $exam->id], [$row->clinic_id, $row->branch_id, $row->patient_id, $row->dentist_id, $row->examination_id]);
        $this->assertSame($data['diagnosis_text'], $row->diagnosis_text);
        $this->getJson("$url/{$row->id}")->assertJsonPath('diagnosis_text', $data['diagnosis_text'])->assertJsonPath('diagnosis_code', 'DENTAL_CARIES')
            ->assertJsonPath('code_name', 'Dental caries')->assertJsonPath('abilities.confirm', true)->assertJsonPath('abilities.resolve', true)
            ->assertJsonPath('abilities.void', true)->assertJsonPath('patient_no', 'PT-000001')->assertHeader('Cache-Control', 'no-store, private');

        $this->patchJson("$url/{$row->id}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
        $this->patchJson("$url/{$row->id}/confirm")->assertStatus(422);
        $this->getJson("$url/{$row->id}")->assertJsonPath('abilities.confirm', false)->assertJsonPath('abilities.resolve', true);
        $this->patchJson("$url/{$row->id}/resolve")->assertOk()->assertJsonPath('status', 'resolved');
        $this->patchJson("$url/{$row->id}/confirm")->assertStatus(422);
        $this->patchJson("$url/{$row->id}/resolve")->assertStatus(422);
        $this->patchJson("$url/{$row->id}/void")->assertOk()->assertJsonPath('status', 'entered_in_error');
        foreach (['confirm', 'resolve', 'void'] as $action) {
            $this->patchJson("$url/{$row->id}/$action")->assertStatus(422);
        }
        $this->getJson("$url/{$row->id}")->assertJsonPath('abilities', ['confirm' => false, 'resolve' => false, 'void' => false])
            ->assertJsonPath('events.3.to_status', 'entered_in_error')->assertJsonCount(4, 'events');
        $this->assertSame([null, 'provisional', 'confirmed', 'resolved'], DB::table('diagnosis_events')->orderBy('id')->pluck('from_status')->all());
        $this->assertSame(1, Diagnosis::count());

        foreach (['created', 'confirmed', 'resolved', 'voided'] as $event) {
            $this->assertSame(1, AuditLog::where('action', 'diagnosis.'.$event)->where('clinic_id', $f['clinic'])->count(), $event);
        }
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get(), DB::table('diagnosis_events')->get()]);
        $this->assertStringNotContainsString('Private diagnosis text', $everything);
        $this->assertStringNotContainsString('متن محرمانه', $everything);
        $this->assertStringNotContainsString('DENTAL_CARIES', $everything);
    }

    public function test_rejects_bad_input_unusable_codes_duplicates_and_unexpected_fields(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $secondPatientExam = $this->examination($f, $f['patient2']);
        $otherExam = $this->examination($other);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true));

        foreach ([
            ['diagnosis_code' => 'GINGIVITIS'],
            ['diagnosis_code' => 'NO_SUCH_CODE'],
            ['diagnosis_code' => 'dental_caries'],
            ['diagnosis_code' => null],
            ['tooth_id' => 999999],
            ['diagnosis_text' => null],
            ['diagnosis_text' => '   '],
            ['diagnosis_text' => str_repeat('x', 2001)],
            ['authored_locale_code' => 'zz-ZZ'],
            ['examination_id' => $secondPatientExam->id],
            ['examination_id' => $otherExam->id],
            ['examination_id' => 999999],
            ['status' => 'confirmed'],
            ['created_by' => 1],
        ] as $bad) {
            $this->postJson($url, $this->data($f, $bad))->assertStatus(422);
        }
        $this->postJson($url.'?x=1', $this->data($f))->assertStatus(422);
        $this->postJson($url, $this->data($f, ['patient_id' => $other['patient']]))->assertNotFound();
        $this->assertSame(0, Diagnosis::count());

        // A code stays usable only while it is active, not archived and reviewed.
        DB::table('diagnosis_codes')->where('code', 'PULPITIS')->update(['is_active' => 0]);
        $this->postJson($url, $this->data($f, ['diagnosis_code' => 'PULPITIS']))->assertStatus(422);
        DB::table('diagnosis_codes')->where('code', 'PULPITIS')->update(['is_active' => 1]);
        config(['diagnosis-codes.reviewed_labels' => ['DENTAL_CARIES' => DB::table('diagnosis_codes')->where('code', 'DENTAL_CARIES')->value('english_name')]]);
        $this->postJson($url, $this->data($f, ['diagnosis_code' => 'PULPITIS']))->assertStatus(422);

        $this->postJson($url, $this->data($f))->assertCreated();
        $this->postJson($url, $this->data($f))->assertStatus(422);
        $this->postJson($url, $this->data($f, ['tooth_id' => null]))->assertCreated();
        $this->postJson($url, $this->data($f, ['tooth_id' => null]))->assertStatus(422);
        $this->postJson($url, $this->data($f, ['tooth_id' => $this->tooth('17'), 'diagnosis_text' => 'Other', 'examination_id' => null]))->assertCreated();
        $this->assertSame(3, Diagnosis::count());

        // A dentist whose assignment ended cannot be the diagnosing dentist.
        DB::table('dentist_branch_assignments')->where('dentist_id', $f['dentist'])->update(['ends_on' => '2026-01-31']);
        $this->postJson($url, $this->data($f, ['tooth_id' => $this->tooth('18')]))->assertStatus(422)->assertJsonValidationErrors('dentist_id');
    }

    public function test_listing_search_filters_sorting_and_pagination_never_expose_code_or_text(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        foreach ([[$f['patient'], '16', 'DENTAL_CARIES'], [$f['patient'], '17', 'PULPITIS'], [$f['patient2'], null, 'DENTAL_CARIES']] as [$patient, $tooth, $code]) {
            $this->postJson($url, $this->data($f, ['patient_id' => $patient, 'tooth_id' => $tooth ? $this->tooth($tooth) : null, 'diagnosis_code' => $code]))->assertCreated();
        }
        $ids = Diagnosis::orderBy('id')->pluck('id');
        $this->patchJson("$url/{$ids[0]}/confirm")->assertOk();
        $this->patchJson("$url/{$ids[1]}/void")->assertOk();

        $list = $this->getJson($url)->assertOk()->assertJsonPath('total', 3)->assertJsonMissingPath('data.0.diagnosis_text')->assertJsonMissingPath('data.0.diagnosis_code');
        $this->assertStringNotContainsString('Private diagnosis text', $list->getContent());
        $this->assertStringNotContainsString('DENTAL_CARIES', $list->getContent());
        $this->getJson("$url?q=PT-000002")->assertJsonPath('total', 1)->assertJsonPath('data.0.patient_no', 'PT-000002');
        $this->getJson("$url?status=confirmed")->assertJsonPath('total', 1);
        $this->getJson("$url?status=entered_in_error")->assertJsonPath('total', 1);
        $this->getJson("$url?patient_id={$f['patient']}")->assertJsonPath('total', 2);
        $this->getJson("$url?tooth_id={$this->tooth('16')}")->assertJsonPath('total', 1);
        $this->getJson("$url?dentist_id={$f['dentist']}")->assertJsonPath('total', 3);
        $this->getJson("$url?from=2099-01-01")->assertJsonPath('total', 0);
        $this->getJson("$url?sort=status&dir=asc&per_page=10")->assertJsonPath('data.0.status', 'confirmed');
        $this->getJson("$url?per_page=10&sort=created_at&dir=desc&page=1")->assertJsonCount(3, 'data');
        $this->getJson("$url?per_page=7")->assertStatus(422);
        $this->getJson("$url?sort=diagnosis_text")->assertStatus(422);
        $this->getJson("$url?status=deleted")->assertStatus(422);

        $options = $this->getJson("$url/options?q=000001")->assertOk()->json();
        $this->assertSame([$f['patient']], array_column($options['patients'], 'id'));
        $this->assertSame(['DENTAL_CARIES', 'PULPITIS'], array_column($options['codes'], 'code'));
        $this->assertSame([$f['dentist']], array_column($options['dentists'], 'id'));
        $this->assertCount(52, $options['teeth']);
        $this->assertContains('fa-AF', $options['languages']);
        $exam = $this->examination($f);
        $this->getJson("$url/options?patient_id={$f['patient']}")->assertJsonPath('examinations.0.id', $exam->id)->assertJsonPath('patients', []);
        $this->getJson("$url/options?patient_id=999999")->assertJsonPath('examinations', []);
    }

    public function test_other_clinics_and_branches_cannot_read_or_change_or_link_records_and_permissions_are_exact(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f))->assertCreated();
        $id = Diagnosis::sole()->id;
        $before = DB::table('diagnoses')->first();

        $this->actingAs($this->staff($other, true))->postJson($this->url($other), $this->data($other, ['patient_id' => $f['patient']]))->assertNotFound();
        $this->postJson($this->url($other), $this->data($other, ['dentist_id' => $f['dentist']]))->assertForbidden();
        $this->getJson($this->url($other))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->url($other)."/$id")->assertNotFound();
        $this->patchJson($this->url($other)."/$id/confirm")->assertNotFound();
        $this->getJson("$url/$id")->assertForbidden();
        $this->patchJson("$url/$id/void")->assertForbidden();
        $this->postJson($url, $this->data($f, ['tooth_id' => null]))->assertForbidden();
        $this->getJson($url)->assertForbidden();

        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->actingAs($this->staff(['branch' => $second] + $f, true))->getJson("$url/$id")->assertForbidden();

        // Missing permissions deny the matching action only.
        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS]))->getJson($url)->assertForbidden();
        $reader = $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_DIAGNOSES]);
        $this->actingAs($reader)->getJson("$url/$id")->assertOk()->assertJsonPath('abilities', ['confirm' => false, 'resolve' => false, 'void' => false]);
        $this->postJson($url, $this->data($f, ['tooth_id' => null]))->assertForbidden();
        $this->patchJson("$url/$id/confirm")->assertForbidden();
        $this->patchJson("$url/$id/resolve")->assertForbidden();
        $this->patchJson("$url/$id/void")->assertForbidden();
        $this->getJson("$url/options")->assertForbidden();
        $confirmOnly = $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_DIAGNOSES, Permission::CONFIRM_DIAGNOSES]);
        $this->actingAs($confirmOnly)->patchJson("$url/$id/resolve")->assertForbidden();
        $this->patchJson("$url/$id/void")->assertForbidden();
        $this->getJson("$url/$id")->assertJsonPath('abilities.confirm', true)->assertJsonPath('abilities.resolve', false);

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson("$url/$id")->assertUnauthorized();
        $this->assertEquals($before, DB::table('diagnoses')->first());
        $this->assertSame(1, AuditLog::where('action', 'like', 'diagnosis.%')->count());
        $this->assertSame(1, DB::table('diagnosis_events')->count());
    }

    public function test_only_the_diagnosing_dentist_may_record_or_change_a_diagnosis(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $manager = $this->staff($f);
        $dentist = $this->staff($f, true);

        // A manager (not linked to any dentist) cannot record, even naming a real dentist.
        $this->actingAs($manager)->postJson($url, $this->data($f))->assertForbidden();
        $this->assertSame(0, Diagnosis::count());
        $this->actingAs($dentist)->postJson($url, $this->data($f))->assertCreated();
        $id = Diagnosis::sole()->id;

        $this->actingAs($manager);
        $this->getJson("$url/$id")->assertOk()->assertJsonPath('abilities', ['confirm' => false, 'resolve' => false, 'void' => false]);
        foreach (['confirm', 'resolve', 'void'] as $action) {
            $this->patchJson("$url/$id/$action")->assertForbidden();
        }
        $this->getJson("$url/options")->assertOk()->assertJsonCount(0, 'dentists');

        // A second dentist of the same branch is not the diagnosing dentist either.
        $department = DB::table('departments')->where('clinic_id', 51)->value('id');
        $position = DB::table('positions')->where('clinic_id', 51)->value('id');
        $otherUser = $this->staff($f);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => 51, 'employee_no' => 'E-2', 'department_id' => $department, 'position_id' => $position,
            'first_name' => 'Other', 'last_name' => 'Dentist', 'hire_date' => '2026-01-01', 'employment_type' => 'permanent', 'status' => 'active', 'user_id' => $otherUser->id]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id');
        $second = DB::table('dentists')->insertGetId(['clinic_id' => 51, 'employee_id' => $employee, 'professional_registration_no' => 'DEMO-DENT-X', 'license_country_code' => 'AF',
            'license_type_id' => $type, 'professional_status' => 'active']);
        DB::table('dentist_branch_assignments')->insert(['clinic_id' => 51, 'dentist_id' => $second, 'branch_id' => $f['branch'], 'starts_on' => '2026-01-01', 'status' => 'active']);
        $this->actingAs($otherUser)->patchJson("$url/$id/confirm")->assertForbidden();
        $this->postJson($url, $this->data($f, ['tooth_id' => null]))->assertForbidden();
        $this->postJson($url, $this->data($f, ['tooth_id' => null, 'dentist_id' => $second]))->assertCreated();
        $this->assertSame('provisional', Diagnosis::find($id)->status->value);
    }

    public function test_closed_patients_are_refused_and_audit_failure_rolls_the_write_back(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f))->assertCreated();
        $id = Diagnosis::sole()->id;

        DB::unprepared("CREATE TRIGGER fail_dx_audit BEFORE INSERT ON audit_logs WHEN NEW.action='diagnosis.confirmed' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->patchJson("$url/$id/confirm")->assertStatus(500)->assertDontSee('Private diagnosis text');
        $this->assertSame('provisional', DB::table('diagnoses')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('diagnosis_events')->count());
        DB::unprepared('DROP TRIGGER fail_dx_audit');
        DB::unprepared("CREATE TRIGGER fail_dx_audit BEFORE INSERT ON audit_logs WHEN NEW.action='diagnosis.created' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->postJson($url, $this->data($f, ['tooth_id' => $this->tooth('17')]))->assertStatus(500);
        $this->assertSame(1, Diagnosis::count());
        $this->assertSame(1, DB::table('diagnosis_events')->count());
        DB::unprepared('DROP TRIGGER fail_dx_audit');

        DB::table('patients')->where('id', $f['patient'])->update(['status' => 'deceased']);
        $this->postJson($url, $this->data($f, ['tooth_id' => $this->tooth('17')]))->assertStatus(422);
        $this->patchJson("$url/$id/confirm")->assertStatus(422);
        $this->getJson("$url/$id")->assertJsonPath('abilities', ['confirm' => false, 'resolve' => false, 'void' => false]);
        $this->assertSame('provisional', Diagnosis::sole()->status->value);
    }

    public function test_screen_renders_for_permitted_staff_without_code_or_text_and_denies_everyone_else(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f))->assertCreated();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('clinic/diagnoses/index')->where('diagnosesUrl', $url)->where('base', $url)
            ->where('canCreate', true)->where('diagnoses.total', 1)->where('diagnoses.data.0.patient_no', 'PT-000001')
            ->has('teeth', 52)->has('dentists', 1)->missing('diagnoses.data.0.diagnosis_text')->missing('diagnoses.data.0.diagnosis_code'));
        $html = $this->get($url)->getContent();
        $this->assertStringNotContainsString('Private diagnosis text', $html);
        $this->assertStringNotContainsString('DENTAL_CARIES', $html);

        $reader = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_DIAGNOSES]);
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('canCreate', false));

        $noDiagnoses = $this->staff($f, false, [Permission::VIEW_PATIENTS]);
        $this->actingAs($noDiagnoses)->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->actingAs($this->staff($other))->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
    }
}
