<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Examinations\Examination;
use App\Models\Patients\PatientToothEvent;
use App\Models\Permissions\Permission;
use App\Models\ToothStatusCodes\ToothStatusCode;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\ToothStatusCodes\ToothStatusCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ToothStatusCodeAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const URL = '/platform/master-data/tooth-status-codes';

    private const GRANTS = [
        Permission::VIEW_TOOTH_STATUS_CODES, Permission::CREATE_TOOTH_STATUS_CODES, Permission::UPDATE_TOOTH_STATUS_CODES,
        Permission::DELETE_TOOTH_STATUS_CODES, Permission::RESTORE_TOOTH_STATUS_CODES,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionCatalog::class)->sync(true);
    }

    /** @param list<string> $grants */
    private function platform(array $grants = self::GRANTS): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'catalog_'.$user->id, 'name' => 'Test staff', 'scope' => 'platform', 'is_system' => false]);
        $user->roles()->attach($role, ['assigned_at' => now(), 'assigned_by' => User::factory()->create()->id]);
        foreach (Permission::whereIn('code', $grants)->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }

        return $user;
    }

    /** @return array<string, mixed> */
    private function draft(string $code = 'CHECK_06', string $name = 'Draft label', bool $active = false): array
    {
        return ['code' => $code, 'english_name' => $name, 'is_active' => $active];
    }

    private function events(string $action): int
    {
        return AuditLog::where('action', 'tooth_status_code.'.$action)->count();
    }

    public function test_default_deny_and_each_action_needs_its_own_permission(): void
    {
        $row = ToothStatusCode::factory()->create();
        $archived = ToothStatusCode::factory()->create();
        DB::table('tooth_status_codes')->where('id', $archived->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);

        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, $this->draft())->assertForbidden();

        $viewer = $this->platform([Permission::VIEW_TOOTH_STATUS_CODES]);
        $this->actingAs($viewer)->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, $this->draft())->assertForbidden();
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'X', 'is_active' => false])->assertForbidden();
        $this->deleteJson(self::URL.'/'.$row->id)->assertForbidden();
        $this->patchJson(self::URL.'/'.$archived->id.'/restore')->assertForbidden();

        foreach ([
            [Permission::CREATE_TOOTH_STATUS_CODES, fn () => $this->postJson(self::URL, $this->draft('ONLY_CREATE'))],
            [Permission::UPDATE_TOOTH_STATUS_CODES, fn () => $this->putJson(self::URL.'/'.$row->id, ['english_name' => $row->english_name, 'is_active' => false])],
            [Permission::DELETE_TOOTH_STATUS_CODES, fn () => $this->deleteJson(self::URL.'/'.$row->id)],
            [Permission::RESTORE_TOOTH_STATUS_CODES, fn () => $this->patchJson(self::URL.'/'.$archived->id.'/restore')],
        ] as [$only, $call]) {
            $this->actingAs($this->platform([$only]))->getJson(self::URL)->assertForbidden();
            $this->actingAs($this->platform([Permission::VIEW_TOOTH_STATUS_CODES, $only]));
            $this->assertNotSame(403, $call()->getStatusCode(), $only);
        }
        $this->assertSame(0, $this->events('updated'));
    }

    public function test_lifecycle_is_audited_and_the_clinical_review_rule_guards_activation_and_renaming(): void
    {
        $actor = $this->platform();
        $this->actingAs($actor);

        $this->postJson(self::URL, $this->draft())->assertRedirect();
        $row = ToothStatusCode::sole();
        $this->assertFalse($row->is_active);
        $this->assertSame(1, $this->events('created'));
        $created = AuditLog::where('action', 'tooth_status_code.created')->sole();
        $this->assertSame($actor->id, $created->actor_id);
        $this->assertSame((string) $row->id, $created->entity_id);
        $this->assertTrue(app(AuditTrail::class)->verify($created));
        $this->assertSame(['code' => 'CHECK_06', 'english_name' => 'Draft label', 'is_active' => '0'],
            DB::table('audit_log_changes')->where('audit_log_id', $created->id)->pluck('new_value', 'field')->all());

        // A duplicate (case and spaces ignored) changes nothing and is not audited.
        $this->postJson(self::URL, $this->draft(' check_06 ', 'Other'))->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertSame(1, ToothStatusCode::count());
        $this->assertSame(1, $this->events('created'));

        // Not reviewed: cannot be activated or renamed.
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'Draft label', 'is_active' => true])->assertStatus(422)->assertJsonValidationErrors('english_name');
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'New label', 'is_active' => false])->assertStatus(422)->assertJsonValidationErrors('english_name');
        $this->assertFalse($row->fresh()->is_active);
        $this->assertSame(0, $this->events('updated'));

        config(['tooth-status-codes.reviewed_labels' => ['CHECK_06' => 'Reviewed label']]);
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'Reviewed label', 'is_active' => true])->assertRedirect();
        $this->assertTrue($row->fresh()->is_active);
        $update = AuditLog::where('action', 'tooth_status_code.updated')->sole();
        $this->assertSame(['english_name' => 'Reviewed label', 'is_active' => '1'],
            DB::table('audit_log_changes')->where('audit_log_id', $update->id)->pluck('new_value', 'field')->all());

        // The same values again: no change, no event.
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'Reviewed label', 'is_active' => true])->assertRedirect();
        $this->assertSame(1, $this->events('updated'));

        $this->deleteJson(self::URL.'/'.$row->id)->assertStatus(422)->assertJsonValidationErrors('tooth_status');
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'Reviewed label', 'is_active' => false])->assertRedirect();
        $this->deleteJson(self::URL.'/'.$row->id)->assertRedirect();
        $this->assertSoftDeleted('tooth_status_codes', ['id' => $row->id]);
        $this->patchJson(self::URL.'/'.$row->id.'/restore')->assertRedirect();
        $this->assertFalse($row->fresh()->is_active);
        $this->patchJson(self::URL.'/'.$row->id.'/restore')->assertNotFound();
        foreach (['archived', 'restored'] as $event) {
            $this->assertSame(1, $this->events($event), $event);
        }
        $this->assertSame(2, $this->events('updated'));
    }

    public function test_validation_rejects_bad_codes_names_and_forbidden_fields(): void
    {
        $this->actingAs($this->platform());
        foreach ([
            ['code', ''], ['code', null], ['code', str_repeat('A', 41)], ['code', 'BAD-CODE'], ['code', 'BAD CODE'], ['code', 'ÄB'], ['code', ['A']],
            ['english_name', ''], ['english_name', null], ['english_name', str_repeat('X', 161)], ['english_name', "bad\0name"], ['english_name', "ab\u{202E}cd"],
            ['is_active', null], ['is_active', 'maybe'], ['id', 5], ['deleted_at', '2026-01-01'],
        ] as [$field, $value]) {
            $this->postJson(self::URL, [...$this->draft('OK_CODE'), $field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, ToothStatusCode::count());
        $this->postJson(self::URL, $this->draft('lower_ok', '  Tooth  '))->assertRedirect();
        $this->assertSame(['LOWER_OK', 'Tooth'], [ToothStatusCode::sole()->code, ToothStatusCode::sole()->english_name]);

        $row = ToothStatusCode::sole();
        config(['tooth-status-codes.reviewed_labels' => ['LOWER_OK' => 'Tooth']]);
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'Tooth', 'is_active' => false, 'code' => 'CHANGED'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson(self::URL.'/'.$row->id, ['english_name' => 'Tooth', 'is_active' => false, 'id' => 9])->assertStatus(422)->assertJsonValidationErrors('id');
        $this->assertSame('LOWER_OK', $row->fresh()->code);
    }

    public function test_archive_guard_retains_codes_referenced_by_real_tooth_events(): void
    {
        $this->actingAs($this->platform());
        $free = ToothStatusCode::factory()->create();
        $used = ToothStatusCode::factory()->create(['is_active' => true]);
        $f = $this->fixture(51, true);
        $exam = Examination::factory()->forBranch(51, $f['branch'])->signed($f['user'])->create([
            'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user'],
        ]);
        PatientToothEvent::factory()->forExamination($exam, $used->code)->create();
        $used->update(['is_active' => false]);
        $this->deleteJson(self::URL.'/'.$used->id)->assertStatus(422)->assertJsonValidationErrors('tooth_status');
        $this->assertNull($used->fresh()->deleted_at);
        $this->deleteJson(self::URL.'/'.$free->id)->assertRedirect();
    }

    public function test_archive_fails_closed_for_an_unexpected_event_schema(): void
    {
        $this->actingAs($this->platform());
        $odd = ToothStatusCode::factory()->create();
        // This test uses its own RefreshDatabase transaction on in-memory SQLite.
        $migration = require database_path('migrations/findings/2026_12_31_211000_create_patient_tooth_events_table.php');
        $migration->down();
        DB::unprepared('CREATE TABLE patient_tooth_events (id INTEGER PRIMARY KEY, something_else TEXT)');
        $this->deleteJson(self::URL.'/'.$odd->id)->assertStatus(422);
        $this->assertNull($odd->fresh()->deleted_at);
    }

    public function test_protected_seeded_codes_cannot_be_archived(): void
    {
        $this->seed(ToothStatusCodeSeeder::class);
        $this->actingAs($this->platform());
        foreach (ToothStatusCode::PROTECTED_CODES as $code) {
            $id = ToothStatusCode::where('code', $code)->value('id');
            $this->deleteJson(self::URL.'/'.$id)->assertStatus(422)->assertJsonValidationErrors('tooth_status');
        }
        $this->assertSame(3, ToothStatusCode::count());
    }

    public function test_listing_searches_filters_sorts_pages_and_flags_review_and_protection(): void
    {
        $this->seed(ToothStatusCodeSeeder::class);
        ToothStatusCode::factory()->create(['code' => 'ZEBRA_ONE', 'english_name' => '50% crown_x']);
        $gone = ToothStatusCode::factory()->create(['code' => 'OLD_CODE', 'english_name' => 'Retired']);
        DB::table('tooth_status_codes')->where('id', $gone->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        config(['tooth-status-codes.reviewed_labels' => ['PRESENT' => 'Present', 'MISSING' => 'Wrong label']]);
        DB::table('tooth_status_codes')->where('code', 'PRESENT')->update(['is_active' => 1]);
        $this->actingAs($this->platform([Permission::VIEW_TOOTH_STATUS_CODES]));

        $list = fn (string $query = '') => $this->getJson(self::URL.($query === '' ? '' : '?'.$query))->assertOk()->json();
        $codes = fn (array $json) => array_column($json['data'], 'code');

        $this->assertSame(['IMPACTED', 'MISSING', 'PRESENT', 'ZEBRA_ONE'], $codes($list()));
        $this->assertSame(['OLD_CODE'], $codes($list('status=archived')));
        $this->assertSame(['PRESENT'], $codes($list('status=active')));
        $this->assertSame(['IMPACTED', 'MISSING', 'ZEBRA_ONE'], $codes($list('status=inactive')));
        $this->assertSame(['IMPACTED', 'MISSING', 'ZEBRA_ONE'], $codes($list('status=pending_review')));
        $this->assertSame(['ZEBRA_ONE'], $codes($list('q=50%25')));
        $this->assertSame(['ZEBRA_ONE'], $codes($list('q=crown_x')));
        $this->assertSame(['ZEBRA_ONE'], $codes($list('q=%25')));
        $this->assertSame([], $codes($list('q=%25%25')));
        $this->assertSame(['PRESENT'], $codes($list('q=prese')));
        $this->assertSame(['ZEBRA_ONE', 'PRESENT', 'MISSING', 'IMPACTED'], $codes($list('sort=code&dir=desc')));
        $this->assertSame(['ZEBRA_ONE', 'IMPACTED', 'MISSING', 'PRESENT'], $codes($list('sort=english_name&dir=asc')));
        $page = $list('per_page=10&page=1');
        $this->assertSame(4, $page['total']);
        $by = array_column($page['data'], null, 'code');
        $this->assertSame([true, true], [$by['PRESENT']['reviewed'], $by['PRESENT']['protected']]);
        $this->assertSame([false, true], [$by['MISSING']['reviewed'], $by['MISSING']['protected']]);
        $this->assertSame([false, false], [$by['ZEBRA_ONE']['reviewed'], $by['ZEBRA_ONE']['protected']]);
        foreach (['per_page=7', 'status=gone', 'sort=id', 'dir=up', 'page=0'] as $bad) {
            $this->getJson(self::URL.'?'.$bad)->assertStatus(422);
        }
    }

    /** @return array{0: User, 1: ClinicBranch} */
    private function branchUser(int $clinic, bool $granted = true): array
    {
        $this->ensureClinic($clinic);
        $branch = ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'B'.random_int(10, 99999), 'name' => 'Test branch', 'status' => 'draft']));
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'fc_'.$member, 'name' => 'Finding reader', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false]);
        if ($granted) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', Permission::VIEW_BRANCH_TOOTH_STATUS_CODES)->value('id')]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        return [$user, $branch];
    }

    public function test_branch_list_shows_only_active_reviewed_codes_and_is_read_only(): void
    {
        $this->seed(ToothStatusCodeSeeder::class);
        DB::table('tooth_status_codes')->whereIn('code', ['PRESENT', 'MISSING'])->update(['is_active' => 1]);
        config(['tooth-status-codes.reviewed_labels' => ['PRESENT' => 'Present', 'IMPACTED' => 'Impacted']]);
        [$user, $branch] = $this->branchUser(41);
        $url = "/clinics/41/branches/{$branch->id}/tooth-status-codes";

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($user);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'PRESENT')
            ->assertJsonMissingPath('data.0.is_active')->assertJsonMissingPath('data.0.deleted_at')->assertHeader('Cache-Control', 'no-store, private');

        // A label that changes after review leaves clinical use at once.
        DB::table('tooth_status_codes')->where('code', 'PRESENT')->update(['english_name' => 'Present (edited)']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'?q=zzz&sort=code&dir=desc&per_page=10')->assertOk();
        $this->getJson($url.'?per_page=7')->assertStatus(422);

        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $verb) {
            $this->{$verb}($url, [])->assertStatus(405);
        }
        $this->getJson("/clinics/42/branches/{$branch->id}/tooth-status-codes")->assertNotFound();

        [$nobody, $other] = $this->branchUser(41, false);
        $this->actingAs($nobody)->getJson("/clinics/41/branches/{$other->id}/tooth-status-codes")->assertForbidden();
        $this->actingAs($nobody)->getJson($url)->assertForbidden();
        $this->actingAs($this->platform())->getJson($url)->assertForbidden();
    }

    public function test_an_audit_failure_rolls_the_change_back(): void
    {
        $this->actingAs($this->platform());
        $row = ToothStatusCode::factory()->create();
        DB::unprepared("CREATE TRIGGER fail_finding_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action LIKE 'tooth_status_code.%' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->withoutExceptionHandling();

        foreach ([
            fn () => $this->postJson(self::URL, $this->draft('NEW_CODE')),
            fn () => $this->deleteJson(self::URL.'/'.$row->id),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected audit failure.');
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, ToothStatusCode::withTrashed()->count());
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_browser_screen_passes_rows_filters_abilities_and_the_sidebar_flag(): void
    {
        $this->withoutVite();
        $this->seed(ToothStatusCodeSeeder::class);
        config(['tooth-status-codes.reviewed_labels' => ['PRESENT' => 'Present']]);
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('errors/forbidden'));

        $this->actingAs($this->platform([Permission::VIEW_TOOTH_STATUS_CODES]))
            ->get(self::URL.'?q=e&status=inactive&sort=code&dir=desc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('tooth-status-codes/index')
                ->where('base', self::URL)->where('filters.status', 'inactive')->where('filters.per_page', '10')
                ->where('abilities', ['create' => false, 'update' => false, 'delete' => false, 'restore' => false])
                ->where('codes.total', 2)->where('codes.data.0.code', 'PRESENT')
                ->where('codes.data.0.reviewed', true)->where('codes.data.0.protected', true)
                ->where('codes.data.1.code', 'IMPACTED')->where('codes.data.1.reviewed', false)
                ->where('can.viewToothStatusCodes', true));

        $this->actingAs($this->platform())->get(self::URL)
            ->assertInertia(fn ($page) => $page->where('abilities', ['create' => true, 'update' => true, 'delete' => true, 'restore' => true]));
    }

    public function test_every_new_screen_and_server_message_has_dari_and_pashto_text(): void
    {
        $source = file_get_contents(resource_path('js/pages/tooth-status-codes/index.tsx'));
        $source .= file_get_contents(app_path('Http/Requests/ToothStatusCodes/ToothStatusCodeRequest.php'))
            .file_get_contents(app_path('Services/ToothStatusCodes/ToothStatusCodeCatalog.php'));
        preg_match_all('/\bt\(\s*"((?:[^"\\\\]|\\\\.)*)"|__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $found);
        $keys = array_unique(array_filter([...$found[1], ...$found[2]]));
        $this->assertGreaterThan(30, count($keys));
        foreach (['fa-AF', 'ps-AF'] as $locale) {
            $strings = json_decode(file_get_contents(base_path("lang/$locale.json")), true, 512, JSON_THROW_ON_ERROR);
            foreach ($keys as $key) {
                $this->assertNotEmpty($strings[stripcslashes($key)] ?? '', "$locale is missing: $key");
            }
        }
    }

    public function test_permissions_are_registered_with_the_right_sensitivity(): void
    {
        $definitions = collect(config('permissions.definitions'));
        foreach ([Permission::VIEW_TOOTH_STATUS_CODES, Permission::VIEW_BRANCH_TOOTH_STATUS_CODES] as $code) {
            $this->assertSame('low', $definitions->firstWhere('code', $code)['sensitivity']);
        }
        foreach ([Permission::CREATE_TOOTH_STATUS_CODES, Permission::UPDATE_TOOTH_STATUS_CODES, Permission::DELETE_TOOTH_STATUS_CODES, Permission::RESTORE_TOOTH_STATUS_CODES] as $code) {
            $this->assertSame('high', $definitions->firstWhere('code', $code)['sensitivity']);
        }
        $this->assertTrue(str_starts_with(Permission::VIEW_BRANCH_TOOTH_STATUS_CODES, 'clinic.'));
        $this->assertTrue(str_starts_with(Permission::VIEW_TOOTH_STATUS_CODES, 'platform.'));
    }
}
