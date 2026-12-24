<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\MedicalConditions\MedicalConditionCatalog;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\LocaleSeeder;
use Database\Seeders\MedicalConditions\MedicalConditionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MedicalConditionAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/medical-conditions';

    private const GRANTS = [
        Permission::VIEW_MEDICAL_CONDITIONS, Permission::CREATE_MEDICAL_CONDITIONS,
        Permission::UPDATE_MEDICAL_CONDITIONS, Permission::DELETE_MEDICAL_CONDITIONS,
        Permission::RESTORE_MEDICAL_CONDITIONS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionCatalog::class)->sync(true);
    }

    private function platform(array $grants = self::GRANTS): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'code' => 'catalog_'.$user->id, 'name' => 'Test staff', 'scope' => 'platform', 'is_system' => false,
        ]);
        $user->roles()->attach($role, ['assigned_at' => now(), 'assigned_by' => User::factory()->create()->id]);
        foreach (Permission::whereIn('code', $grants)->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }

        return $user;
    }

    public function test_browser_screen_filters_and_paginates_with_read_only_controls(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        MedicalCondition::factory()->count(11)->sequence(fn ($sequence) => [
            'code' => sprintf('TEST_%02d', $sequence->index),
        ])->create();
        MedicalCondition::factory()->create(['code' => 'TESTX']);
        $this->actingAs($this->platform([Permission::VIEW_MEDICAL_CONDITIONS]))
            ->get(self::URL.'?q=TEST_&status=inactive&sort=code&dir=desc&per_page=10&page=2')
            ->assertInertia(fn ($page) => $page->component('medical-conditions/index')
                ->where('branch', false)->where('abilities.create', false)->where('abilities.update', false)
                ->where('translationAbilities.view', false)->where('translationAbilities.update', false)
                ->where('conditions.total', 11)->where('conditions.data.0.code', 'TEST_00'));
    }

    public function test_inertia_writes_are_audited_once_and_duplicate_does_not_change_the_catalog(): void
    {
        $actor = $this->platform();
        $this->actingAs($actor)->from(self::URL)->withHeader('X-Inertia', 'true');
        $draft = ['code' => 'CHECK_06', 'name' => 'Draft label', 'is_active' => false];
        $this->post(self::URL, $draft)->assertStatus(303)->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $row = MedicalCondition::sole();
        $created = AuditLog::where('entity_type', 'medical_condition')->sole();
        $this->assertSame('medical_condition.created', $created->action);

        $this->post(self::URL, ['code' => ' check_06 ', 'name' => 'Other label', 'is_active' => false])
            ->assertRedirect(self::URL)->assertSessionHasErrors('code');
        $this->assertSame('Draft label', MedicalCondition::sole()->name);
        $this->assertTrue($created->is(AuditLog::where('entity_type', 'medical_condition')->sole()));

        config(['medical-conditions.reviewed_labels' => ['CHECK_06' => 'Reviewed label']]);
        $this->put(self::URL.'/'.$row->id, ['name' => 'Reviewed label', 'is_active' => true])
            ->assertStatus(303)->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertTrue($row->refresh()->is_active);
        $this->assertSame('Reviewed label', $row->name);
        $this->assertSame('CHECK_06', $row->code);
        $events = AuditLog::where('entity_type', 'medical_condition')->get();
        $this->assertCount(2, $events);
        $this->assertSame('medical_condition.updated', $events->reject(fn ($event) => $event->is($created))->sole()->action);
        foreach ($events as $event) {
            $this->assertSame((string) $row->id, $event->entity_id);
            $this->assertSame($actor->id, $event->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_default_deny_and_read_only_grants(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(self::URL)->assertForbidden();
        $this->actingAs($this->platform([Permission::CREATE_MEDICAL_CONDITIONS]))->postJson(self::URL)->assertForbidden();
        $reader = $this->platform([Permission::VIEW_MEDICAL_CONDITIONS]);
        $this->actingAs($reader)->getJson(self::URL)->assertOk()->assertJsonPath('total', 0);
        $this->postJson(self::URL)->assertForbidden();
        $this->putJson(self::URL.'/1')->assertForbidden();
        $this->deleteJson(self::URL.'/1')->assertForbidden();
        $this->patchJson(self::URL.'/1/restore')->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(MedicalConditionCatalog::class)->save($reader, null, []);
    }

    public function test_reviewed_changes_are_signed_and_archive_restores_inactive(): void
    {
        $actor = $this->platform();
        $this->actingAs($actor);
        $draft = ['code' => ' test_01 ', 'name' => 'Candidate', 'is_active' => false];
        $this->postJson(self::URL, $draft)->assertStatus(303);
        $row = MedicalCondition::sole();
        $this->assertSame('TEST_01', $row->code);
        $url = self::URL.'/'.$row->id;
        $update = ['name' => 'Reviewed test label', 'is_active' => true];
        $this->putJson($url, $update)->assertUnprocessable()->assertJsonValidationErrors('name');
        config(['medical-conditions.reviewed_labels' => ['TEST_01' => 'Reviewed test label']]);
        $this->putJson($url, $update)->assertStatus(303);
        $this->assertTrue($row->refresh()->is_active);
        $this->assertSame($update['name'], $row->name);
        $this->deleteJson($url)->assertUnprocessable();
        $this->putJson($url, ['is_active' => false] + $update)->assertStatus(303);
        $this->deleteJson($url)->assertStatus(303);
        $this->assertSoftDeleted($row);
        $this->getJson(self::URL)->assertJsonPath('total', 0);
        $this->getJson(self::URL.'?status=archived')->assertJsonPath('total', 1);
        $this->postJson(self::URL, $draft)->assertJsonValidationErrors('code');
        $this->patchJson($url.'/restore')->assertStatus(303);
        $this->assertFalse(MedicalCondition::sole()->is_active);
        $logs = AuditLog::where('entity_type', 'medical_condition')->get();
        $this->assertEqualsCanonicalizing(['medical_condition.created', 'medical_condition.updated', 'medical_condition.updated',
            'medical_condition.archived', 'medical_condition.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($actor->id, $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_invalid_inputs_protected_codes_and_unreviewed_publication_are_refused(): void
    {
        $this->actingAs($this->platform());
        $this->seed(MedicalConditionSeeder::class);
        $row = MedicalCondition::where('code', 'ASTHMA')->sole();
        $url = self::URL.'/'.$row->id;
        $this->deleteJson($url)->assertJsonValidationErrors('condition');
        $this->putJson($url, ['code' => 'NEW', 'name' => $row->name, 'is_active' => false])->assertJsonValidationErrors('code');
        $this->putJson($url, ['name' => 'Replacement', 'is_active' => false])->assertJsonValidationErrors('name');
        $this->postJson(self::URL, ['code' => 'asthma', 'name' => 'Different', 'is_active' => false])->assertJsonValidationErrors('code');
        $this->postJson(self::URL, ['code' => 'X', 'name' => 'Unknown', 'is_active' => true])->assertJsonValidationErrors('name');
        $this->postJson(self::URL, ['code' => 'A B', 'name' => "Hidden\u{202E}", 'is_active' => 2, 'deleted_at' => now()])
            ->assertJsonValidationErrors(['code', 'name', 'is_active', 'deleted_at']);
        $this->assertDatabaseCount('medical_conditions', 4);
    }

    public function test_referenced_rows_are_retained_and_unknown_dependency_shapes_fail_closed(): void
    {
        $this->actingAs($this->platform());
        $row = MedicalCondition::factory()->create();
        $this->seed(LocaleSeeder::class);
        DB::table('medical_condition_translations')->insert(['condition_id' => $row->id, 'locale_code' => 'en', 'display_name' => 'Label']);
        $this->deleteJson(self::URL.'/'.$row->id)->assertJsonValidationErrors('condition');
        DB::table('medical_condition_translations')->update(['deleted_at' => now()]);
        DB::statement('ALTER TABLE patient_medical_conditions RENAME COLUMN condition_id TO other_id');
        $this->deleteJson(self::URL.'/'.$row->id)->assertJsonValidationErrors('condition');
        $this->assertFalse($row->refresh()->trashed());
    }

    public function test_failed_audit_rolls_back_create(): void
    {
        $user = $this->platform();
        DB::unprepared("CREATE TRIGGER reject_catalog_audit BEFORE INSERT ON audit_logs
            WHEN NEW.entity_type = 'medical_condition' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try {
            app(MedicalConditionCatalog::class)->save($user, null, ['code' => 'TEST', 'name' => 'Draft', 'is_active' => false]);
            $this->fail('Audit failure expected.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('fixture failure', $error->getMessage());
        }
        $this->assertDatabaseCount('medical_conditions', 0);
    }

    public function test_branch_membership_limits_staff_to_active_reviewed_entries(): void
    {
        $this->ensureClinic(50);
        $user = User::factory()->create(['scope' => 'clinic']);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'TEST', 'name' => 'Test']);
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'OTHER', 'name' => 'Other']);
        $url = "/clinics/50/branches/$branch/medical-conditions";
        $this->actingAs($user)->getJson($url)->assertForbidden();
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'test_staff', 'scope' => 'clinic', 'clinic_id' => 50, 'name' => 'Test', 'is_system' => false,
        ]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);
        $this->getJson($url)->assertForbidden();
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => Permission::where('code', Permission::VIEW_BRANCH_MEDICAL_CONDITIONS)->sole()->id]);
        MedicalCondition::factory()->create();
        MedicalCondition::factory()->create(['code' => 'CHECKED', 'name' => 'Reviewed example', 'is_active' => true]);
        $this->getJson($url)->assertOk()->assertJsonPath('total', 0);
        MedicalCondition::factory()->create(['code' => 'UNREVIEWED', 'is_active' => true]);
        config(['medical-conditions.reviewed_labels' => ['UNREVIEWED' => 'Different label', 'CHECKED' => 'Reviewed example']]);
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'CHECKED');
        $this->withoutVite()->get($url)->assertInertia(fn ($page) => $page
            ->component('medical-conditions/index')->where('branch', true)
            ->where('clinicContext.medicalConditions', true)
            ->where('abilities.create', false)->where('abilities.update', false)
            ->where('abilities.delete', false)->where('abilities.restore', false)
            ->where('conditions.total', 1)->where('conditions.data.0.code', 'CHECKED'));
        $this->getJson($url.'?status=archived')->assertUnprocessable();
        $this->getJson("/clinics/50/branches/$other/medical-conditions")->assertForbidden();
        $this->getJson("/clinics/51/branches/$branch/medical-conditions")->assertNotFound();
        $this->getJson(self::URL)->assertForbidden();
    }
}
