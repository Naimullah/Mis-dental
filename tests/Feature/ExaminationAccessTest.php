<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Examinations\Examination;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExaminationAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::CREATE_EXAMINATIONS,
        Permission::UPDATE_EXAMINATIONS, Permission::SIGN_EXAMINATIONS, Permission::AMEND_EXAMINATIONS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, bool $examiner = false, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'exam_'.$user->id, 'name' => 'Exam staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        if ($examiner) {
            DB::table('employees')->where('clinic_id', $f['clinic'])->where('employee_no', 'E-1')->update(['user_id' => $user->id]);
        }

        return $user;
    }

    /** @param array<string, int> $f */
    private function url(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/examinations";
    }

    /**
     * @param  array<string, int>  $f
     * @return array<string, int|string>
     */
    private function data(array $f): array
    {
        return ['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'examined_at' => '2026-02-01 10:30:00',
            'chief_complaint' => 'Private complaint', 'clinical_notes' => "  متن محرمانه\nPrivate note  "];
    }

    public function test_screen_and_choices_respect_branch_and_action_permissions(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f))->assertCreated();
        $id = Examination::sole()->id;
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('clinic/examinations/index')->where('examinationsUrl', $url)
            ->where('canCreate', true)->where('examinations.data.0.patient_no', 'PT-000001')
            ->missing('examinations.data.0.clinical_notes')->missing('examinations.data.0.chief_complaint'));
        $this->getJson("$url/options?q=000001")->assertJsonCount(1)->assertJsonPath('0.id', $f['patient']);
        $this->getJson("$url/options?patient_id=".$other['patient'])->assertNotFound();
        $this->getJson("$url/$id")->assertJsonPath('abilities.sign', true);
        $this->actingAs($this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS]));
        $this->get($url)->assertInertia(fn ($page) => $page->where('canCreate', false));
        $this->getJson("$url/options")->assertForbidden();
        $this->getJson("$url/$id")->assertJsonPath('abilities.sign', false)->assertJsonPath('abilities.update', false);
    }

    public function test_sign_and_repeated_amendments_preserve_versions_and_signed_audits(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $data = $this->data($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $data)->assertCreated()->assertJsonPath('status', 'draft')->assertJsonMissingPath('clinical_notes');
        $id = Examination::sole()->id;
        $this->getJson($url.'?q=PT-000001&status=draft')->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.chief_complaint')->assertJsonMissingPath('data.0.clinical_notes');
        $this->getJson("$url/$id")->assertJsonPath('clinical_notes', $data['clinical_notes'])->assertHeader('Cache-Control', 'no-store, private');
        unset($data['patient_id']);
        $data['chief_complaint'] = 'Corrected complaint';
        $this->putJson("$url/$id", $data)->assertOk();
        $change = ['chief_complaint' => 'Corrected complaint', 'clinical_notes' => 'Amended private text'];
        $this->patchJson("$url/$id/amend", $change)->assertUnprocessable();
        $this->patchJson("$url/$id/sign")->assertOk()->assertJsonPath('status', 'signed');
        $this->patchJson("$url/$id/sign")->assertUnprocessable();
        $this->putJson("$url/$id", $data)->assertUnprocessable();
        $this->patchJson("$url/$id/amend", $change)->assertOk();
        $this->patchJson("$url/$id/amend", $change)->assertUnprocessable();
        $this->patchJson("$url/$id/amend", ['clinical_notes' => 'Final revision'] + $change)->assertOk();
        $this->getJson("$url/$id")->assertJsonPath('status', 'amended')->assertJsonCount(3, 'versions')
            ->assertJsonPath('versions.0.clinical_notes', $data['clinical_notes'])->assertJsonPath('versions.1.clinical_notes', $change['clinical_notes'])
            ->assertJsonPath('versions.2.clinical_notes', 'Final revision');
        $logs = AuditLog::where('entity_type', 'examination')->orderBy('id')->get();
        $this->assertSame(['examination.created', 'examination.updated', 'examination.signed', 'examination.amended', 'examination.amended'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        foreach (['complaint text', 'Private complaint', 'Corrected complaint', 'Private note', 'Amended private text', 'Final revision'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_filtered_pages_are_ordered_and_exclude_clinical_text(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true));
        $ids = [];
        for ($day = 1; $day <= 12; $day++) {
            $ids[$day] = $this->postJson($url, [
                'examined_at' => sprintf('2026-02-%02d 10:00:00', $day),
            ] + $this->data($f))->assertCreated()->json('id');
        }
        $query = "$url?q=pt-000001&status=draft&dentist_id=".$f['dentist'].'&from=2026-02-02&to=2026-02-12&sort=examined_at&dir=asc&per_page=10';
        $this->getJson($query)->assertOk()->assertJsonPath('total', 11)->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.id', $ids[2])->assertJsonPath('data.9.id', $ids[11])
            ->assertDontSee('Private note')->assertDontSee('Private complaint');
        $this->getJson($query.'&page=2')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[12]);
        $this->getJson("$url?to=2026-02-03")->assertJsonPath('total', 3)->assertJsonPath('data.0.id', $ids[3]);
        $this->getJson("$url?sort=clinical_notes")->assertJsonValidationErrors('sort');
    }

    public function test_branch_clinic_and_examiner_checks(): void
    {
        $f = $this->fixture(51);
        $g = $this->fixture(52);
        $url = $this->url($f);
        $data = $this->data($f);
        $dentist = $this->staff($f, true);
        $this->actingAs($this->staff($f))->postJson($url, $data)->assertCreated();
        $id = Examination::sole()->id;
        $this->patchJson("$url/$id/sign")->assertForbidden();
        $other = $this->staff($g, true);
        $this->actingAs($other)->getJson($url)->assertForbidden();
        $theirs = $this->url($g);
        $this->getJson($theirs)->assertJsonPath('total', 0);
        $this->getJson("$theirs/$id")->assertNotFound();
        $edit = $this->data($g);
        unset($edit['patient_id']);
        $edit['clinical_notes'] = 'Rejected edit';
        $this->putJson("$theirs/$id", $edit)->assertNotFound();
        $this->putJson("$url/$id", $edit)->assertForbidden();
        $this->patchJson("$theirs/$id/sign")->assertNotFound();
        $this->postJson($theirs, $data)->assertNotFound();
        $this->postJson($theirs, ['dentist_id' => $f['dentist']] + $this->data($g))->assertJsonValidationErrors('dentist_id');
        $same = $f;
        $same['branch'] = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other']);
        $this->actingAs($this->staff($same))->getJson("$url/$id")->assertForbidden();
        $edit['dentist_id'] = $f['dentist'];
        $this->putJson("$url/$id", $edit)->assertForbidden();
        $this->patchJson("$url/$id/sign")->assertForbidden();
        $this->assertSame($data['clinical_notes'], Examination::sole()->clinical_notes);
        $this->assertSame(1, AuditLog::where('entity_type', 'examination')->count());
        $this->actingAs($this->staff($f, false, [Permission::VIEW_PATIENTS]))->getJson($url)->assertForbidden();
        $this->actingAs($this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS]))->postJson($url, $data)->assertForbidden();
        $this->actingAs($dentist)->patchJson("$url/$id/sign")->assertOk();
        $this->actingAs($this->staff($f))->patchJson("$url/$id/amend", ['chief_complaint' => 'X', 'clinical_notes' => 'Y'])->assertForbidden();
    }

    public function test_link_validation_and_input_privacy(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $this->actingAs($this->staff($f));
        $data = $this->data($f);
        $this->post($url, ['status' => 'signed'] + $data)->assertSessionHasErrors('examination')->assertSessionMissing('_old_input.chief_complaint')->assertSessionMissing('_old_input.clinical_notes');
        foreach (['clinical_notes' => str_repeat('x', 8001), 'chief_complaint' => " \n ", 'examined_at' => now()->addDay()->toDateTimeString(), 'authored_locale_code' => 'bad'] as $key => $value) {
            $this->postJson($url, [$key => $value] + $data)->assertJsonValidationErrors($key);
        }
        $this->postJson($url, ['appointment_id' => $this->appointment($f)] + $data)->assertJsonValidationErrors('appointment_id');
        $apt = $this->appointment($f, 2, ['status' => 'arrived', 'source' => 'walk_in']);
        $this->postJson($url, ['appointment_id' => $apt, 'patient_id' => $f['patient2']] + $data)->assertJsonValidationErrors('appointment_id');
        $this->postJson($url, ['appointment_id' => $apt] + $data)->assertCreated();
        $this->postJson($url, ['appointment_id' => $apt] + $data)->assertJsonValidationErrors('appointment_id');
    }

    public function test_assignment_locale_and_patient_status_are_rechecked_before_signing(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true));
        $data = $this->data($f);
        $this->postJson($url, ['examined_at' => '2025-12-30 10:30:00'] + $data)->assertJsonValidationErrors('dentist_id');
        $this->postJson($url, $data)->assertCreated();
        $id = Examination::sole()->id;
        DB::table('dentist_branch_assignments')->where('dentist_id', $f['dentist'])->update(['ends_on' => '2026-01-31']);
        $this->patchJson("$url/$id/sign")->assertJsonValidationErrors('dentist_id');
        DB::table('patients')->where('id', $f['patient'])->update(['status' => 'deceased']);
        $this->patchJson("$url/$id/sign")->assertJsonValidationErrors('patient_id');
        $this->assertDatabaseCount('examination_note_versions', 0);
    }

    public function test_failed_audit_rolls_back_signature_and_note_version(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f))->assertCreated();
        $id = Examination::sole()->id;
        DB::unprepared("CREATE TRIGGER fail_exam_audit BEFORE INSERT ON audit_logs WHEN NEW.action='examination.signed' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->patchJson("$url/$id/sign")->assertStatus(500)->assertDontSee('Private note');
        $this->assertDatabaseCount('examination_note_versions', 0);
        $this->assertDatabaseHas('examinations', ['id' => $id, 'status' => 'draft', 'signed_by' => null]);
    }
}
