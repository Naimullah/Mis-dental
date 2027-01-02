<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\DentalFindings\DentalFinding;
use App\Models\Examinations\Examination;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Database\Seeders\FindingCodes\FindingCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DentalFindingAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS, Permission::CREATE_DENTAL_FINDINGS,
        Permission::UPDATE_DENTAL_FINDINGS, Permission::WITHDRAW_DENTAL_FINDINGS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FindingCodeSeeder::class);
        // Seeded codes are inactive until clinically reviewed: review and activate two of them for these tests.
        $reviewed = DB::table('finding_codes')->whereIn('code', ['CARIES', 'MISSING_TOOTH'])->pluck('english_name', 'code')->all();
        config(['finding-codes.reviewed_labels' => $reviewed]);
        DB::table('finding_codes')->whereIn('code', array_keys($reviewed))->update(['is_active' => 1]);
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
        $role = DB::table('roles')->insertGetId(['code' => 'find_'.$user->id, 'name' => 'Finding staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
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
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/dental-findings";
    }

    /** @param array<string, int> $f */
    private function examination(array $f, string $state = 'draft'): Examination
    {
        $factory = Examination::factory()->forBranch($f['clinic'], $f['branch'])
            ->state(['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user'], 'examined_at' => '2026-02-01 10:30:00']);
        if ($state === 'signed') {
            $factory = $factory->signed($f['user']);
        }

        return $factory->create();
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    /**
     * @param  array<string, int>  $f
     * @return array<string, mixed>
     */
    private function data(array $f, Examination $examination, array $override = []): array
    {
        return $override + ['examination_id' => $examination->id, 'tooth_id' => $this->tooth('16'), 'finding_code' => 'CARIES', 'severity' => 'moderate',
            'notes' => "  متن محرمانه\nPrivate finding note  "];
    }

    public function test_create_update_withdraw_are_audited_without_notes_and_withdrawn_rows_stay(): void
    {
        $f = $this->fixture(51);
        $exam = $this->examination($f);
        $url = $this->url($f);
        $data = $this->data($f, $exam);

        $this->actingAs($this->staff($f))->postJson($url, $data)->assertCreated()->assertJsonPath('status', 'recorded')->assertJsonMissingPath('notes');
        $row = DentalFinding::sole();
        $this->assertSame([$f['clinic'], $f['branch'], $f['patient'], $exam->id], [$row->clinic_id, $row->branch_id, $row->patient_id, $row->examination_id]);
        $this->assertSame(trim($data['notes']), $row->notes, 'surrounding spaces are trimmed; inner line breaks are kept');
        $this->getJson("$url/{$row->id}")->assertJsonPath('notes', trim($data['notes']))->assertJsonPath('abilities.update', true)
            ->assertJsonPath('abilities.withdraw', true)->assertJsonPath('patient_no', 'PT-000001')->assertHeader('Cache-Control', 'no-store, private');

        $this->putJson("$url/{$row->id}", ['severity' => 'severe', 'notes' => null])->assertOk();
        $this->assertSame('severe', $row->fresh()->severity->value);
        $this->assertNull($row->fresh()->notes);
        $this->putJson("$url/{$row->id}", ['severity' => 'severe', 'notes' => null])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'dental_finding.updated')->count(), 'an unchanged save is not audited');

        $this->patchJson("$url/{$row->id}/withdraw")->assertOk()->assertJsonPath('status', 'withdrawn');
        $this->assertNotNull($row->fresh()->withdrawn_at);
        $this->putJson("$url/{$row->id}", ['severity' => 'mild'])->assertStatus(422);
        $this->patchJson("$url/{$row->id}/withdraw")->assertStatus(422);
        $this->getJson("$url/{$row->id}")->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.withdraw', false);
        $this->assertSame(1, DentalFinding::count());

        foreach (['created', 'updated', 'withdrawn'] as $event) {
            $this->assertSame(1, AuditLog::where('action', 'dental_finding.'.$event)->where('clinic_id', $f['clinic'])->count(), $event);
        }
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        $this->assertStringNotContainsString('Private finding note', $everything);
        $this->assertStringNotContainsString('متن محرمانه', $everything);
        $this->assertStringContainsString('CARIES', $everything);
    }

    public function test_surfaces_are_clinic_scoped_and_frozen_with_the_original_tooth(): void
    {
        $this->seed(\Database\Seeders\ToothSurfaceSeeder::class);
        $f = $this->fixture(51);
        $this->actingAs($this->staff($f));
        $url = $this->url($f);
        $ids = DB::table('tooth_surfaces')->whereIn('code', ['M', 'B', 'D'])->pluck('id')->all();
        $data = $this->data($f, $this->examination($f), ['tooth_id' => $this->tooth('11'), 'surface_ids' => $ids]);
        $this->postJson($url, ['tooth_id' => null] + $data)->assertUnprocessable();
        $this->postJson($url, ['surface_ids' => [$ids[0], $ids[0]]] + $data)->assertUnprocessable();
        $this->postJson($url, ['surface_ids' => [999999]] + $data)->assertUnprocessable();
        $this->assertDatabaseCount('dental_findings', 0);
        $id = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->getJson("$url/$id")->assertJsonPath('surface_codes', ['B', 'D', 'M']);
        $this->getJson($url)->assertJsonPath('data.0.surface_codes', ['B', 'D', 'M']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dental_finding.created', 'branch_id' => $f['branch']]);
        $this->putJson("$url/$id", ['severity' => 'mild', 'surface_ids' => []])->assertUnprocessable();
        $this->patchJson("$url/$id/withdraw")->assertOk();
        $this->assertDatabaseCount('dental_finding_surfaces', 3);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('dental_finding_surfaces')->where('finding_id', $id)->delete();
    }

    public function test_rejects_bad_input_inactive_or_unreviewed_codes_duplicates_and_unexpected_fields(): void
    {
        $f = $this->fixture(51);
        $exam = $this->examination($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f));

        foreach ([
            ['finding_code' => 'RESTORATION'],
            ['finding_code' => 'NO_SUCH_CODE'],
            ['finding_code' => 'caries'],
            ['tooth_id' => 999999],
            ['severity' => 'critical'],
            ['severity' => null],
            ['notes' => str_repeat('x', 2001)],
            ['recorded_at' => '2099-01-01 00:00:00'],
            ['recorded_at' => 'tomorrow'],
            ['patient_id' => 1],
            ['status' => 'withdrawn'],
        ] as $bad) {
            $this->postJson($url, $this->data($f, $exam, $bad))->assertStatus(422);
        }
        $this->postJson($url.'?x=1', $this->data($f, $exam))->assertStatus(422);
        $this->assertSame(0, DentalFinding::count());

        // The code stays usable only while it is active and reviewed.
        DB::table('finding_codes')->where('code', 'MISSING_TOOTH')->update(['is_active' => 0]);
        $this->postJson($url, $this->data($f, $exam, ['finding_code' => 'MISSING_TOOTH']))->assertStatus(422);
        DB::table('finding_codes')->where('code', 'MISSING_TOOTH')->update(['is_active' => 1]);
        config(['finding-codes.reviewed_labels' => ['MISSING_TOOTH' => 'Another label']]);
        $this->postJson($url, $this->data($f, $exam, ['finding_code' => 'MISSING_TOOTH']))->assertStatus(422);
        config(['finding-codes.reviewed_labels' => ['CARIES' => DB::table('finding_codes')->where('code', 'CARIES')->value('english_name')]]);

        $this->postJson($url, $this->data($f, $exam))->assertCreated();
        $this->postJson($url, $this->data($f, $exam, ['severity' => 'mild']))->assertStatus(422);
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => null]))->assertCreated();
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => null]))->assertStatus(422);
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => $this->tooth('17'), 'notes' => null, 'recorded_at' => '2026-02-01 11:00:00']))->assertCreated();
        $this->assertSame(3, DentalFinding::count());
    }

    public function test_listing_search_filters_sorting_and_pagination_never_expose_notes(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51);
        $exam = $this->examination($f);
        $second = Examination::factory()->forBranch($f['clinic'], $f['branch'])
            ->state(['patient_id' => $f['patient2'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user'], 'examined_at' => '2026-02-01 10:30:00'])->create();
        $url = $this->url($f);
        $this->actingAs($this->staff($f));
        foreach ([[$exam, '16', 'CARIES', 'mild', '2026-02-01 11:00:00'], [$exam, '17', 'CARIES', 'severe', '2026-02-01 12:00:00'],
            [$exam, '18', 'MISSING_TOOTH', 'moderate', '2026-02-02 09:00:00'], [$second, '21', 'CARIES', 'mild', '2026-02-03 09:00:00']] as [$e, $tooth, $code, $severity, $at]) {
            $this->postJson($url, $this->data($f, $e, ['tooth_id' => $this->tooth($tooth), 'finding_code' => $code, 'severity' => $severity, 'recorded_at' => $at]))->assertCreated();
        }
        $this->getJson($url)->assertOk()->assertJsonPath('total', 4)->assertJsonPath('data.0.recorded_at', fn ($v) => str_starts_with((string) $v, '2026-02-03'))
            ->assertJsonMissingPath('data.0.notes')->assertJsonPath('data.0.patient_no', 'PT-000002');
        $this->assertStringNotContainsString('Private finding note', $this->get($url)->getContent());
        $this->getJson("$url?q=PT-000002")->assertJsonPath('total', 1);
        $this->getJson("$url?finding_code=MISSING_TOOTH")->assertJsonPath('total', 1);
        $this->getJson("$url?severity=mild")->assertJsonPath('total', 2);
        $this->getJson("$url?examination_id={$second->id}")->assertJsonPath('total', 1);
        $this->getJson("$url?from=2026-02-02&to=2026-02-02")->assertJsonPath('total', 1);
        $this->getJson("$url?sort=severity&dir=asc&per_page=10")->assertJsonPath('data.0.severity', 'mild');
        $this->getJson("$url?per_page=10&sort=tooth_id&dir=asc&page=1")->assertJsonPath('data.0.tooth_id', $this->tooth('16'));
        $pageOne = $this->getJson("$url?per_page=10&sort=recorded_at&dir=desc&status=recorded")->json('data.*.id');
        $this->assertCount(4, $pageOne);
        $this->getJson("$url?per_page=7")->assertStatus(422);
        $this->getJson("$url?sort=notes")->assertStatus(422);
        $this->getJson("$url?status=deleted")->assertStatus(422);

        $options = $this->getJson("$url/options?q=000001")->assertOk()->json();
        $this->assertSame([$exam->id], array_column($options['examinations'], 'id'));
        $this->assertSame(['CARIES', 'MISSING_TOOTH'], array_column($options['codes'], 'code'));
        $this->assertCount(52, $options['teeth']);
    }

    public function test_other_clinics_and_branches_cannot_read_or_change_or_link_records(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $exam = $this->examination($f);
        $otherExam = $this->examination($other);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, $this->data($f, $exam))->assertCreated();
        $id = DentalFinding::sole()->id;
        $before = DB::table('dental_findings')->first();

        // Linking another clinic's examination, through either clinic's URL.
        $this->postJson($url, $this->data($f, $otherExam))->assertNotFound();
        $this->actingAs($this->staff($other))->postJson($this->url($other), $this->data($other, $exam))->assertNotFound();

        // Another clinic cannot read or change the row through its own or the owner clinic's URL.
        $outsider = $this->staff($other);
        $this->actingAs($outsider);
        $this->getJson($this->url($other))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->url($other)."/$id")->assertNotFound();
        $this->putJson($this->url($other)."/$id", ['severity' => 'severe'])->assertNotFound();
        $this->patchJson($this->url($other)."/$id/withdraw")->assertNotFound();
        $this->getJson("$url/$id")->assertForbidden();
        $this->putJson("$url/$id", ['severity' => 'severe'])->assertForbidden();
        $this->patchJson("$url/$id/withdraw")->assertForbidden();
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => null]))->assertForbidden();
        $this->getJson($url)->assertForbidden();

        // A user of the same clinic without membership at this branch is denied too.
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $sameClinic = $this->staff(['branch' => $second] + $f);
        $this->actingAs($sameClinic)->getJson("$url/$id")->assertForbidden();
        $this->getJson($url)->assertForbidden();

        // Missing permissions deny the matching action only.
        $this->actingAs($this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS]))->getJson($url)->assertForbidden();
        $reader = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS]);
        $this->actingAs($reader)->getJson("$url/$id")->assertOk()->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.withdraw', false);
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => null]))->assertForbidden();
        $this->putJson("$url/$id", ['severity' => 'severe'])->assertForbidden();
        $this->patchJson("$url/$id/withdraw")->assertForbidden();
        $this->getJson("$url/options")->assertForbidden();
        $this->actingAs($this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS, Permission::UPDATE_DENTAL_FINDINGS]))
            ->patchJson("$url/$id/withdraw")->assertForbidden();

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson("$url/$id")->assertUnauthorized();
        $this->assertEquals($before, DB::table('dental_findings')->first());
        $this->assertSame(1, AuditLog::where('action', 'like', 'dental_finding.%')->count());
    }

    public function test_signed_examinations_allow_only_the_examining_dentist_to_add_or_withdraw_and_never_edit(): void
    {
        $f = $this->fixture(51);
        $draft = $this->examination($f);
        $url = $this->url($f);
        $manager = $this->staff($f);
        $dentist = $this->staff($f, true);

        $this->actingAs($manager)->postJson($url, $this->data($f, $draft))->assertCreated();
        $id = DentalFinding::sole()->id;
        // Sign the examination (the schema allows it once, through its own service in production).
        DB::table('examinations')->where('id', $draft->id)->update(['status' => 'signed', 'signed_at' => '2026-02-01 12:00:00', 'signed_by' => $f['user']]);

        $this->getJson("$url/$id")->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.withdraw', false);
        $this->postJson($url, $this->data($f, $draft, ['tooth_id' => $this->tooth('17')]))->assertForbidden();
        $this->patchJson("$url/$id/withdraw")->assertForbidden();
        $this->putJson("$url/$id", ['severity' => 'mild'])->assertStatus(422);
        $this->getJson("$url/options")->assertJsonCount(0, 'examinations');

        $this->actingAs($dentist);
        $this->getJson("$url/options")->assertJsonPath('examinations.0.id', $draft->id);
        $this->getJson("$url/$id")->assertJsonPath('abilities.withdraw', true)->assertJsonPath('abilities.update', false);
        $this->putJson("$url/$id", ['severity' => 'mild'])->assertStatus(422);
        $this->postJson($url, $this->data($f, $draft, ['tooth_id' => $this->tooth('17')]))->assertCreated();
        $this->patchJson("$url/$id/withdraw")->assertOk();
        $this->assertSame(['recorded' => 1, 'withdrawn' => 1], DentalFinding::selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame('moderate', DentalFinding::find($id)->severity->value, 'a signed examination keeps the original finding');
    }

    public function test_closed_patients_are_refused_and_audit_failure_rolls_the_write_back(): void
    {
        $f = $this->fixture(51);
        $exam = $this->examination($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, $this->data($f, $exam))->assertCreated();
        $id = DentalFinding::sole()->id;

        DB::unprepared("CREATE TRIGGER fail_finding_audit BEFORE INSERT ON audit_logs WHEN NEW.action='dental_finding.withdrawn' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->patchJson("$url/$id/withdraw")->assertStatus(500);
        $this->assertSame('recorded', DB::table('dental_findings')->where('id', $id)->value('status'));
        DB::unprepared('DROP TRIGGER fail_finding_audit');
        DB::unprepared("CREATE TRIGGER fail_finding_audit BEFORE INSERT ON audit_logs WHEN NEW.action='dental_finding.created' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => $this->tooth('17')]))->assertStatus(500);
        $this->assertSame(1, DentalFinding::count());
        DB::unprepared('DROP TRIGGER fail_finding_audit');

        DB::table('patients')->where('id', $f['patient'])->update(['status' => 'deceased']);
        $this->postJson($url, $this->data($f, $exam, ['tooth_id' => $this->tooth('17')]))->assertStatus(422);
        $this->putJson("$url/$id", ['severity' => 'mild'])->assertStatus(422);
        $this->patchJson("$url/$id/withdraw")->assertStatus(422);
        $this->getJson("$url/$id")->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.withdraw', false);
        $this->assertSame(1, DentalFinding::count());
        $this->assertSame('recorded', DentalFinding::sole()->status->value);
    }

    public function test_screen_renders_for_permitted_staff_with_no_notes_and_denies_everyone_else(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $exam = $this->examination($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, $this->data($f, $exam))->assertCreated();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('clinic/dental-findings/index')->where('dentalFindingsUrl', $url)->where('base', $url)
            ->where('canCreate', true)->where('findings.total', 1)->where('findings.data.0.patient_no', 'PT-000001')
            ->where('findings.data.0.finding_code', 'CARIES')->has('teeth', 52)->has('codes', 3)
            ->missing('findings.data.0.notes'));
        $this->assertStringNotContainsString('Private finding note', $this->get($url)->getContent());

        $reader = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS]);
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('canCreate', false));

        // Without the finding permission or in another clinic the screen answers with the access-denied page (still 403).
        $noFindings = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS]);
        $this->actingAs($noFindings)->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->actingAs($this->staff($other))->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
    }
}
