<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\ConsentTemplates\ConsentTemplateService;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConsentTemplateAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/clinic/41/consent-templates';

    private const DRAFT = ['consent_code' => ' test_01 ', 'consent_type' => ' general ', 'is_active' => false];

    private const UPDATE = ['consent_type' => 'SURGICAL', 'is_active' => true];

    private const GRANTS = [
        Permission::VIEW_CONSENT_TEMPLATES, Permission::CREATE_CONSENT_TEMPLATES,
        Permission::UPDATE_CONSENT_TEMPLATES, Permission::ARCHIVE_CONSENT_TEMPLATES,
        Permission::RESTORE_CONSENT_TEMPLATES,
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
        app(RoleCatalog::class)->sync(true);
        foreach ([41, 42] as $id) {
            $this->ensureClinic($id);
            DB::table('clinics')->where('id', $id)->update(['status' => 'active']);
            DB::table('clinic_branches')->insert(['id' => $id, 'clinic_id' => $id, 'code' => 'MAIN', 'name' => 'Test']);
        }
    }

    /** @param list<string> $grants */
    private function member(array $grants = self::GRANTS, string $role = 'clinic_admin', int $clinicId = 41): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinicId, 'branch_id' => $clinicId, 'user_id' => $user->id, 'status' => 'active',
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'),
        ]);
        $roleId = DB::table('roles')->where('code', $role)->where('scope', 'clinic')->sole()->id;
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'role_id' => $roleId, 'assigned_by' => User::factory()->create()->id,
        ]);
        foreach (Permission::whereIn('code', $grants)->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $id]);
        }

        return $user;
    }

    public function test_browser_listing_filters_sorts_and_paginates_only_this_clinics_templates(): void
    {
        $this->withoutVite();
        $this->actingAs($this->member([Permission::VIEW_CONSENT_TEMPLATES]));
        $this->get(self::URL)->assertInertia(fn ($page) => $page->component('clinic/consent-templates/index')
            ->where('base', self::URL)->where('clinicContext.consentTemplates', true)
            ->where('templates.total', 0)->where('abilities.create', false)->where('abilities.update', false)
            ->where('abilities.delete', false)->where('abilities.restore', false));
        ConsentTemplate::factory()->count(11)->sequence(fn ($sequence) => [
            'consent_code' => sprintf('FORM_%02d', $sequence->index),
        ])->create(['clinic_id' => 41]);
        ConsentTemplate::factory()->create(['clinic_id' => 42, 'consent_code' => 'FORM_FOREIGN']);
        ConsentTemplate::factory()->create(['clinic_id' => 41, 'consent_code' => 'FORMX']);
        ConsentTemplate::factory()->create(['clinic_id' => 41, 'consent_code' => 'FORM_ACTIVE', 'is_active' => true]);
        $this->get(self::URL.'?q=FORM_&sort=consent_code&dir=desc&status=inactive&per_page=10&page=2')
            ->assertInertia(fn ($page) => $page->component('clinic/consent-templates/index')
                ->where('templates.total', 11)->where('templates.current_page', 2)
                ->has('templates.data', 1)->where('templates.data.0.consent_code', 'FORM_00'));
    }

    public function test_browser_permissions_and_access_denied_screen_after_revocation(): void
    {
        $this->withoutVite();
        $actor = $this->member();
        $this->actingAs($actor)->get(self::URL)->assertInertia(fn ($page) => $page
            ->component('clinic/consent-templates/index')->where('abilities.create', true)
            ->where('abilities.update', true)->where('abilities.delete', true)->where('abilities.restore', true));
        DB::table('user_branch_roles')->whereIn('membership_id', DB::table('user_branch_memberships')
            ->where('user_id', $actor->id)->select('id'))->delete();
        $this->get(self::URL)->assertForbidden()->assertInertia(fn ($page) => $page
            ->component('errors/forbidden')->where('clinicContext.consentTemplates', false));
        $this->withHeader('X-Inertia', 'true')->post(self::URL, self::DRAFT)
            ->assertForbidden()->assertJsonPath('component', 'errors/forbidden');
        $this->assertDatabaseCount('consent_templates', 0);
    }

    public function test_default_deny_and_read_only_admin_cannot_mutate(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(self::URL)->assertForbidden();
        $this->actingAs($this->member([]))->getJson(self::URL)->assertForbidden();
        $this->actingAs($this->member(self::GRANTS, 'clinic_sub_admin'))->getJson(self::URL)->assertForbidden();
        $reader = $this->member([Permission::VIEW_CONSENT_TEMPLATES]);
        $this->actingAs($reader)->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, self::DRAFT)->assertForbidden();
        $this->putJson(self::URL.'/1', self::UPDATE)->assertForbidden();
        $this->deleteJson(self::URL.'/1')->assertForbidden();
        $this->patchJson(self::URL.'/1/restore')->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(ConsentTemplateService::class)->save($reader, 41, null, self::DRAFT);
    }

    public function test_future_membership_and_revoked_permissions_do_not_authorize(): void
    {
        $user = $this->member();
        $this->actingAs($user)->getJson(self::URL)->assertOk();
        DB::table('role_permissions')->where('role_id', DB::table('roles')->where('code', 'clinic_admin')->sole()->id)
            ->where('permission_id', Permission::where('code', Permission::CREATE_CONSENT_TEMPLATES)->sole()->id)->delete();
        $this->postJson(self::URL, self::DRAFT)->assertForbidden();
        $this->travel(-2)->days();
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_two_admins_can_use_the_same_code_but_only_change_and_audit_their_own_template(): void
    {
        $first = $this->member();
        $second = $this->member(clinicId: 42);
        $otherUrl = '/clinic/42/consent-templates';
        $this->actingAs($first)->postJson(self::URL, self::DRAFT)->assertStatus(303);
        $original = ConsentTemplate::forClinic(41)->sole();
        $this->actingAs($second)->getJson(self::URL)->assertForbidden();
        $this->getJson($otherUrl)->assertJsonPath('total', 0);
        $this->postJson($otherUrl, self::DRAFT)->assertStatus(303);
        $other = ConsentTemplate::forClinic(42)->sole();
        $this->assertSame($original->consent_code, $other->consent_code);

        $this->putJson(self::URL.'/'.$original->id, self::UPDATE)->assertForbidden();
        $this->putJson($otherUrl.'/'.$original->id, self::UPDATE)->assertNotFound();
        $this->deleteJson($otherUrl.'/'.$original->id)->assertNotFound();
        $this->putJson($otherUrl.'/'.$other->id, self::UPDATE)->assertStatus(303);
        $this->assertSame('SURGICAL', $other->refresh()->consent_type);
        $this->assertTrue($other->is_active);
        $this->actingAs($first)->getJson(self::URL.'?q=SURGICAL')->assertJsonPath('total', 0);
        $this->getJson($otherUrl)->assertForbidden();
        $this->assertSame('GENERAL', $original->refresh()->consent_type);
        $this->assertFalse($original->is_active);
        $this->assertNotSoftDeleted($original);

        $logs = AuditLog::where('entity_type', 'consent_template')->get();
        $this->assertCount(3, $logs);
        foreach ([$original, $other] as $row) {
            $events = $logs->where('entity_id', (string) $row->id);
            $expected = $row->is($original) ? ['consent_template.created'] : ['consent_template.created', 'consent_template.updated'];
            $this->assertEqualsCanonicalizing($expected, $events->pluck('action')->all());
            foreach ($events as $event) {
                $this->assertSame($row->clinic_id, $event->clinic_id);
                $this->assertSame($row->is($original) ? $first->id : $second->id, $event->actor_id);
                $this->assertTrue(app(AuditTrail::class)->verify($event));
            }
        }
    }

    public function test_cross_clinic_ids_and_search_cannot_disclose_or_modify_foreign_rows(): void
    {
        $foreign = ConsentTemplate::factory()->create(['clinic_id' => 42, 'consent_code' => 'TEST_01']);
        $this->actingAs($this->member())->getJson('/clinic/42/consent-templates')->assertForbidden();
        $this->postJson('/clinic/42/consent-templates', self::DRAFT)->assertForbidden();
        $this->getJson(self::URL.'?q=GENERAL')->assertJsonPath('total', 0);
        $this->postJson(self::URL, ['clinic_id' => 42] + self::DRAFT)->assertJsonValidationErrors('clinic_id');
        $this->postJson(self::URL, self::DRAFT)->assertStatus(303);
        $this->getJson(self::URL.'?q=TEST_')->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', ConsentTemplate::forClinic(41)->sole()->id);
        $url = self::URL.'/'.$foreign->id;
        $this->putJson($url, self::UPDATE)->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->assertFalse($foreign->refresh()->is_active);
        $foreign->delete();
        $this->getJson(self::URL.'?status=archived')->assertJsonPath('total', 0);
        $this->patchJson($url.'/restore')->assertNotFound();
        $this->assertSoftDeleted($foreign);
        $this->assertDatabaseMissing('audit_logs', ['clinic_id' => 42, 'entity_type' => 'consent_template']);
    }

    public function test_valid_changes_are_signed_once_and_archive_reserves_the_code(): void
    {
        $actor = $this->member();
        $this->actingAs($actor)->postJson(self::URL, self::DRAFT)->assertStatus(303);
        $row = ConsentTemplate::forClinic(41)->sole();
        $url = self::URL.'/'.$row->id;
        $this->assertSame('TEST_01', $row->consent_code);
        $this->assertSame('GENERAL', $row->consent_type);
        $this->putJson($url, self::UPDATE)->assertStatus(303);
        $this->assertTrue($row->refresh()->is_active);
        $this->assertSame('SURGICAL', $row->consent_type);
        $this->putJson($url, self::UPDATE)->assertStatus(303);
        $this->deleteJson($url)->assertJsonValidationErrors('template');
        $this->putJson($url, ['is_active' => false] + self::UPDATE)->assertStatus(303);
        $this->deleteJson($url)->assertStatus(303);
        $this->assertSoftDeleted($row);
        $this->postJson(self::URL, self::DRAFT)->assertJsonValidationErrors('consent_code');
        $this->patchJson($url.'/restore')->assertStatus(303);
        $this->assertFalse(ConsentTemplate::forClinic(41)->sole()->is_active);
        $this->patchJson($url.'/restore')->assertNotFound();
        $logs = AuditLog::where('entity_type', 'consent_template')->get();
        $this->assertEqualsCanonicalizing(['consent_template.created', 'consent_template.updated',
            'consent_template.updated', 'consent_template.archived', 'consent_template.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame('clinic', $log->scope);
            $this->assertSame(41, $log->clinic_id);
            $this->assertSame($actor->id, $log->actor_id);
            $this->assertSame((string) $row->id, $log->entity_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_validation_and_retention_guards(): void
    {
        $row = ConsentTemplate::factory()->create(['clinic_id' => 41]);
        $url = self::URL.'/'.$row->id;
        $this->actingAs($this->member())->postJson(self::URL, [
            'consent_code' => 'BAD CODE', 'consent_type' => str_repeat('T', 41), 'is_active' => 2,
        ])->assertJsonValidationErrors(['consent_code', 'consent_type', 'is_active']);
        $this->putJson($url, ['consent_code' => 'NEW', 'clinic_id' => 42, 'deleted_at' => null] + self::UPDATE)
            ->assertJsonValidationErrors(['consent_code', 'clinic_id', 'deleted_at']);
        config(['consent-templates.protected_codes' => [$row->consent_code]]);
        $this->deleteJson($url)->assertJsonValidationErrors('template');
        config(['consent-templates.protected_codes' => []]);
        DB::statement('DROP TABLE IF EXISTS consent_template_versions');
        DB::statement('CREATE TABLE consent_template_versions (clinic_id INTEGER, template_id INTEGER)');
        DB::table('consent_template_versions')->insert(['clinic_id' => 41, 'template_id' => $row->id]);
        $this->deleteJson($url)->assertJsonValidationErrors('template');
        DB::statement('ALTER TABLE consent_template_versions RENAME COLUMN template_id TO unknown_key');
        $this->deleteJson($url)->assertJsonValidationErrors('template');
        $this->assertNotSoftDeleted($row);
    }

    public function test_audit_failure_rolls_back_update(): void
    {
        $row = ConsentTemplate::factory()->create(['clinic_id' => 41]);
        $actor = $this->member();
        DB::unprepared("CREATE TRIGGER reject_template_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'consent_template.updated' BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        try {
            app(ConsentTemplateService::class)->save($actor, 41, $row->id, self::UPDATE);
            $this->fail('Expected audit failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('audit unavailable', $error->getMessage());
        }
        $this->assertFalse($row->refresh()->is_active);
        $this->assertSame('GENERAL', $row->consent_type);
    }
}
