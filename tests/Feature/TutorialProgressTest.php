<?php

namespace Tests\Feature;

use App\Models\Tutorials\TutorialProgress;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
use Database\Seeders\Content\TutorialProgressSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class TutorialProgressTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/tutorial-progress';
    private User $owner;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->member = $this->member(51);
        config(['role-permissions.owner_user_id' => $this->owner->id,
            'tutorial-progress.clinics' => [$this->owner->id => 51]]);
        TutorialStep::factory()->withLanguage()->create(['step_code' => 'orientation', 'is_active' => true]);
        $this->actingAs($this->owner)->from(self::URL);
    }

    private function member(int $clinic): User
    {
        $this->ensureClinic($clinic);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'MAIN', 'name' => 'Test', 'is_main_branch' => 1, 'status' => 'draft']);
        $this->activate($clinic);
        DB::table('clinics')->where('id', $clinic)->update(['status' => 'active']);
        $user = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert(['clinic_id' => $clinic, 'branch_id' => $branch, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);

        return $user;
    }

    private function activate(int $clinic): void
    {
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Demo entity',
            'registration_number' => 'DEMO-'.$clinic, 'registration_status' => 'registered', 'registered_at' => '2026-01-01',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        DB::table('clinic_branches')->where('clinic_id', $clinic)->update(['legal_entity_id' => $entity, 'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN', 'default_locale_code' => DB::table('locales')->value('code'), 'status' => 'active']);
    }

    private function input(): array
    {
        return ['step_code' => 'orientation', 'user_id' => $this->member->id, 'completed' => false];
    }

    public function test_create_update_archive_and_restore_are_audited_and_idempotent(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $row = TutorialProgress::sole();
        $url = self::URL.'/'.$row->id;
        $this->assertNull($row->completed_at);
        $this->patch($url, ['completed' => true])->assertSessionHasNoErrors();
        $stamp = $row->fresh()->completed_at;
        $this->assertNotNull($stamp);
        $this->patch($url, ['completed' => true])->assertSessionHasNoErrors();
        $this->patch($url.'/archive')->assertSessionHasNoErrors();
        $this->assertSoftDeleted($row);
        $this->postJson(self::URL, $this->input())->assertUnprocessable();
        $this->get(self::URL.'?status=archived')->assertOk()->assertInertia(fn (Page $p) => $p->has('rows.data', 1));
        $this->patch($url.'/restore')->assertSessionHasNoErrors();
        $this->assertTrue($stamp->equalTo(TutorialProgress::sole()->completed_at));
        $this->assertSame(4, DB::table('audit_logs')->where('clinic_id', 51)->where('entity_type', 'tutorial_progress')->count());
        foreach (['created', 'completed', 'archived', 'restored'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['clinic_id' => 51, 'actor_id' => $this->owner->id,
                'entity_id' => (string) $row->id, 'action' => 'tutorial_progress.'.$action]);
        }
        $this->expectException(QueryException::class);
        $row->forceDelete();
    }

    public function test_tenant_isolation_and_fresh_authorization(): void
    {
        $foreign = $this->member(52);
        $this->postJson(self::URL, ['user_id' => $foreign->id] + $this->input())->assertUnprocessable();
        $this->postJson(self::URL, ['clinic_id' => 52] + $this->input())->assertUnprocessable();
        $this->postJson(self::URL, ['completed_at' => now()] + $this->input())->assertUnprocessable();
        $other = TutorialProgress::factory()->create(['clinic_id' => 52, 'user_id' => $foreign->id, 'step_code' => 'orientation']);
        $personal = TutorialProgress::factory()->create(['step_code' => 'orientation']);
        $this->get(self::URL)->assertOk()->assertInertia(fn (Page $p) => $p->has('rows.data', 0)
            ->has('members', 1)->where('members.0.id', $this->member->id));
        foreach ([$other, $personal] as $hidden) {
            $url = self::URL.'/'.$hidden->id;
            $this->patchJson($url, ['completed' => true])->assertNotFound();
            $this->patchJson($url.'/archive')->assertNotFound();
            $this->patchJson($url.'/restore')->assertNotFound();
            $this->assertNull($hidden->fresh()->completed_at);
        }
        config(['tutorial-progress.clinics' => []]);
        $this->get(self::URL)->assertForbidden();
        $this->postJson(self::URL, $this->input())->assertForbidden();
        $plain = User::factory()->create();
        config(['tutorial-progress.clinics' => [$plain->id => 51, $this->member->id => 51]]);
        foreach ([$plain, $this->member] as $actor) {
            $this->actingAs($actor)->get(self::URL)->assertForbidden();
            $this->postJson(self::URL, $this->input())->assertForbidden();
        }
    }

    public function test_archive_checks_and_filters(): void
    {
        TutorialStep::factory()->withLanguage()->create(['step_code' => 'welcome', 'is_active' => true]);
        $this->post(self::URL, ['step_code' => 'welcome'] + $this->input())->assertSessionHasNoErrors();
        $id = TutorialProgress::sole()->id;
        $this->patchJson(self::URL.'/'.$id.'/archive')->assertUnprocessable();
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->get(self::URL.'?q=orient&status=incomplete&sort=step_code')->assertInertia(fn (Page $p) => $p
            ->has('rows.data', 1)->where('rows.data.0.step_code', 'orientation'));
        $url = self::URL.'/'.TutorialProgress::where('step_code', 'orientation')->sole()->id;
        $this->patch($url.'/archive')->assertSessionHasNoErrors();
        DB::table('users')->where('id', $this->member->id)->update(['is_active' => false]);
        $this->patchJson($url.'/restore')->assertUnprocessable();
        $this->assertDatabaseCount('tutorial_progress', 2);
    }

    public function test_audit_failure_rolls_back_creation(): void
    {
        DB::statement("CREATE TRIGGER reject_progress BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'no audit'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(self::URL, $this->input());
            $this->fail('Unaudited write succeeded');
        } catch (QueryException $error) {
            $this->assertStringContainsString('no audit', $error->getMessage());
        }
        $this->assertDatabaseCount('tutorial_progress', 0);
    }

    public function test_upgrade_rejects_orphans_preserves_scope_and_keeps_step_guard(): void
    {
        $migration = require database_path('migrations/content/2027_01_01_000400_scope_tutorial_progress.php');
        $migration->down();
        $date = '2026-01-15 10:30:00';
        DB::table('tutorial_progress')->insert([
            ['id' => 81, 'clinic_id' => null, 'user_id' => $this->owner->id, 'step_code' => 'missing', 'completed_at' => $date],
            ['id' => 82, 'clinic_id' => 51, 'user_id' => $this->member->id, 'step_code' => 'orientation', 'completed_at' => $date],
        ]);
        try {
            $migration->up();
            $this->fail('Orphan accepted');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('invalid tutorial progress', $error->getMessage());
        }
        $this->assertDatabaseCount('tutorial_progress', 2);
        DB::table('tutorial_progress')->where('id', 81)->update(['step_code' => 'orientation']);
        $migration->up();
        $this->assertDatabaseHas('tutorial_progress', ['id' => 81, 'clinic_id' => null, 'completed_at' => $date]);
        $this->assertDatabaseHas('tutorial_progress', ['id' => 82, 'clinic_id' => 51, 'completed_at' => $date]);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(tutorial_progress)'));
        DB::table('tutorial_steps')->where('step_code', 'orientation')->update(['is_active' => false]);
        $this->expectException(QueryException::class);
        DB::table('tutorial_steps')->where('step_code', 'orientation')->update(['deleted_at' => now()]);
    }

    public function test_view_grant_only_and_pagination(): void
    {
        $viewer = User::factory()->create();
        app(\App\Services\Permissions\PermissionCatalog::class)->sync(true);
        $role = DB::table('roles')->insertGetId(['code' => 'training_viewer', 'name' => 'Training viewer',
            'scope' => 'platform', 'is_system' => true, 'clinic_id' => null]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')
            ->where('code', \App\Models\Permissions\Permission::VIEW_TUTORIAL_PROGRESS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        config(['tutorial-progress.clinics' => [$viewer->id => 51]]);
        TutorialProgress::factory()->count(16)->create(['clinic_id' => 51, 'user_id' => $this->member->id]);
        $this->actingAs($viewer)->get(self::URL.'?page=2')->assertOk()->assertInertia(fn (Page $p) => $p
            ->has('rows.data', 1)->where('rows.total', 16)->has('members', 0)
            ->where('abilities.update', false)->where('abilities.archive', false));
        $this->postJson(self::URL, $this->input())->assertForbidden();
        $this->patchJson(self::URL.'/1', ['completed' => true])->assertForbidden();
        $this->patchJson(self::URL.'/1/archive')->assertForbidden();
        $this->patchJson(self::URL.'/1/restore')->assertForbidden();
    }

    public function test_ineligible_steps_and_inactive_members_cannot_be_assigned(): void
    {
        DB::table('roles')->insert(['code' => 'unassigned', 'scope' => 'clinic', 'clinic_id' => null, 'name' => 'Unassigned', 'is_system' => true]);
        TutorialStep::factory()->withLanguage()->create(['step_code' => 'restricted', 'is_active' => true, 'applies_to_role' => 'unassigned']);
        TutorialStep::factory()->withLanguage()->create(['step_code' => 'inactive', 'is_active' => false]);
        foreach (['restricted', 'inactive', 'missing', str_repeat('a', 41)] as $code) {
            $this->postJson(self::URL, ['step_code' => $code] + $this->input())->assertUnprocessable();
        }
        DB::table('users')->where('id', $this->member->id)->update(['is_active' => false]);
        $this->postJson(self::URL, $this->input())->assertUnprocessable();
        $this->assertDatabaseCount('tutorial_progress', 0);
    }

    public function test_fixture_can_be_replayed(): void
    {
        $this->seed(TutorialProgressSeeder::class);
        $this->seed(TutorialProgressSeeder::class);
        $this->assertDatabaseCount('tutorial_progress', 1);
        $this->assertNotNull(TutorialProgress::sole()->completed_at);
    }
}
