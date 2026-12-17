<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Genders\Gender;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\GenderSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GenderCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/genders';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    public function test_seed_is_idempotent_and_database_protects_catalog(): void
    {
        $this->seed(GenderSeeder::class);
        Gender::findOrFail('other')->update(['english_name' => 'Local label', 'is_active' => false]);
        $this->seed(GenderSeeder::class);
        $this->assertSame(['female', 'male', 'other', 'unknown'], Gender::query()->orderBy('code')->pluck('code')->all());
        $this->assertDatabaseHas('genders', ['code' => 'other', 'english_name' => 'Local label', 'is_active' => false]);
        $this->assertDatabaseHas('genders', ['code' => 'female', 'english_name' => 'Female', 'is_active' => true]);
        $this->assertDatabaseHas('genders', ['code' => 'male', 'english_name' => 'Male', 'is_active' => true]);
        $this->assertDatabaseHas('genders', ['code' => 'unknown', 'english_name' => 'Unknown', 'is_active' => true]);
        $this->assertSame(4, AuditLog::query()->where('entity_type', 'gender')->where('source', 'console')->count());
        foreach ([
            fn () => DB::table('genders')->where('code', 'other')->update(['code' => 'renamed']),
            fn () => DB::table('genders')->where('code', 'other')->delete(),
            fn () => DB::statement("INSERT OR REPLACE INTO genders (code, english_name) VALUES ('other', 'Replacement')"),
            fn () => DB::table('genders')->insert(['code' => 'blank', 'english_name' => ' ']),
            fn () => DB::table('genders')->insert(['code' => 'blank', 'english_name' => "\t\n"]),
            fn () => DB::table('genders')->insert(['code' => 'invalid', 'english_name' => 'Label', 'is_active' => 2]),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Invalid catalog write succeeded.');
            } catch (QueryException) {
                $this->assertDatabaseCount('genders', 4);
            }
        }
    }

    public function test_approved_operations_validate_audit_and_roll_back(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        $payload = ['code' => 'example', 'english_name' => 'Example'];
        $this->post(self::URL, $payload)->assertSessionHasNoErrors();
        $this->assertTrue(Gender::findOrFail('example')->is_active);
        $this->post(self::URL, $payload)->assertSessionHasErrors('code');
        $this->put(self::URL.'/example', ['code' => 'replacement', 'english_name' => 'After'])->assertSessionHasErrors('code');
        $this->put(self::URL.'/example', ['english_name' => 'After'])->assertSessionHasNoErrors();
        $this->patch(self::URL.'/example/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->get(self::URL.'?state=inactive&q=after&sort=english_name&direction=desc&per_page=10')
            ->assertInertia(fn (Assert $page) => $page->where('genders.total', 1)->where('genders.per_page', 10));
        $this->get(self::URL.'/example')->assertInertia(fn (Assert $page) => $page->where('selected.code', 'example'));
        $this->patch(self::URL.'/example/status', ['is_active' => true])->assertSessionHasNoErrors();
        $this->delete(self::URL.'/example')->assertMethodNotAllowed();

        $logs = AuditLog::query()->where('entity_type', 'gender')->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(['gender.created', 'gender.updated', 'gender.deactivated', 'gender.activated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }

        DB::unprepared("CREATE TRIGGER reject_gender_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'gender' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        $this->post(self::URL, ['code' => 'rollback', 'english_name' => 'Rollback'])->assertServerError();
        $this->assertDatabaseMissing('genders', ['code' => 'rollback']);
    }

    public function test_default_deny_and_platform_view_grant_does_not_allow_writes(): void
    {
        $this->withoutVite();
        $this->get(self::URL)->assertRedirect('/login');
        $viewer = User::factory()->create();
        config(['master_data.open_access' => true]);
        $this->actingAs($viewer)->get(self::URL)->assertForbidden();
        $permission = Permission::factory()->create(['code' => Permission::VIEW_GENDERS]);
        $role = DB::table('roles')->insertGetId(['code' => 'gender_viewer', 'name' => 'Gender viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, ['code' => 'blocked', 'english_name' => 'Blocked'])->assertForbidden();
        $this->assertDatabaseCount('genders', 0);
    }

    public function test_clinical_view_requires_an_effective_branch_grant(): void
    {
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'TWO', 'name' => 'Two']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $assigner = User::factory()->create();
        $url = "/clinics/50/branches/{$branch}/genders";
        $this->actingAs($staff)->get($url)->assertForbidden();
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $staff->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $permission = Permission::factory()->create(['code' => Permission::VIEW_BRANCH_GENDERS]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'gender_clinical_viewer', 'name' => 'Clinical viewer', 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $assigner->id]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('base', $url));
        $this->get("/clinics/51/branches/{$other}/genders")->assertForbidden();
        $this->get("/clinics/51/branches/{$branch}/genders")->assertNotFound();
        $this->post($url, ['code' => 'blocked', 'english_name' => 'Blocked'])->assertMethodNotAllowed();
        DB::table('user_branch_memberships')->where('id', $member)->update(['status' => 'revoked']);
        $this->get($url)->assertForbidden();
    }
}
