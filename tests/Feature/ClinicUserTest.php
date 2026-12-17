<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicUserTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-users';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_create_edit_deactivate_and_list_clinic_accounts(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->payload())->assertSessionHasNoErrors();
        $account = User::query()->where('username', 'zahra')->sole();
        $this->assertSame('clinic', $account->scope);
        $this->assertTrue(Hash::check('Str0ng-Passw0rd!', $account->password));

        $this->put(self::URL."/{$account->id}", ['username' => 'zahra', 'name' => 'Zahra N', 'email' => 'zahra@example.test'])
            ->assertSessionHasNoErrors();
        $this->put(self::URL."/{$account->id}", [
            'username' => 'zahra',
            'name' => 'Zahra N',
            'email' => 'zahra@example.test',
            'password' => 'New-Str0ng-Passw0rd!',
            'password_confirmation' => 'New-Str0ng-Passw0rd!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('New-Str0ng-Passw0rd!', $account->fresh()->password));
        $this->get(self::URL.'?q=zahra&status=active')->assertInertia(fn (Assert $page) => $page
            ->has('accounts.data', 1)->where('accounts.data.0.name', 'Zahra N')->where('accounts.data.0.clinic_name', null)
            ->missing('accounts.data.0.password'));
        $this->patch(self::URL."/{$account->id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($account->fresh()->is_active);
        foreach (['created', 'updated', 'password_changed', 'deactivated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'user.'.$event, 'entity_id' => (string) $account->id]);
        }
    }

    public function test_scope_cannot_be_changed_and_platform_accounts_are_out_of_reach(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->payload(['scope' => 'platform']))->assertSessionHasErrors('scope');
        $other = User::factory()->create();
        $this->put(self::URL."/{$other->id}", ['username' => 'taken', 'name' => 'X', 'email' => 'x@example.test'])->assertNotFound();
        $this->patch(self::URL."/{$other->id}/status", ['is_active' => false])->assertNotFound();
        $this->assertTrue($other->fresh()->is_active);
    }

    public function test_view_and_manage_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'clinic_user_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_CLINIC_USERS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);

        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, $this->payload())->assertForbidden();

        $target = User::factory()->create(['scope' => 'clinic']);
        $this->post(self::URL."/{$target->id}/temporary-password", [
            'password' => 'Temp-Password1!',
            'password_confirmation' => 'Temp-Password1!',
        ])->assertForbidden();
        $this->assertFalse($target->fresh()->password_change_required);
    }

    public function test_temporary_password_forces_change_and_revokes_sessions_and_reset_tokens(): void
    {
        $target = User::factory()->create(['scope' => 'clinic']);
        $temporaryPassword = 'Temp-Password1!';
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'clinic-user-session',
            'user_id' => $target->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => time(),
        ]);
        $resetToken = Password::broker()->createToken($target);

        $this->actingAs($this->owner)->post(self::URL."/{$target->id}/temporary-password", [
            'password' => $temporaryPassword,
            'password_confirmation' => $temporaryPassword,
        ])->assertSessionHasNoErrors();

        $target->refresh();
        $this->assertTrue(Hash::check($temporaryPassword, $target->password));
        $this->assertTrue($target->password_change_required);
        $this->assertDatabaseMissing('sessions', ['id' => 'clinic-user-session']);
        $this->assertFalse(Password::broker()->tokenExists($target, $resetToken));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.temporary_password_set',
            'entity_id' => (string) $target->id,
        ]);
        $this->assertStringNotContainsString($temporaryPassword, DB::table('audit_logs')->get()->toJson());

        $this->actingAs($target)->get(self::URL)->assertRedirect(route('security.edit'));
        $newPassword = 'Fresh-Password2!';
        $this->put(route('user-password.update'), [
            'current_password' => $temporaryPassword,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($target->fresh()->password_change_required);
        $this->assertTrue(Hash::check($newPassword, $target->fresh()->password));
    }

    /** The open-access switch is on, as in the local .env, and must still not open anything to clinic users. */
    public function test_a_clinic_user_reaches_no_platform_page_or_action(): void
    {
        config(['master_data.open_access' => true]);
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->assertFalse($clinicUser->can('manage-master-data'));
        $this->assertTrue($this->owner->can('manage-master-data'));

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'platform/')) {
                continue;
            }
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $status = $this->actingAs($clinicUser)->call($method, $uri)->getStatusCode();
                // Not found is acceptable: the placeholder record does not exist.
                $this->assertContains($status, [403, 404], "{$method} {$uri} answered {$status}");
                $checked++;
            }
        }
        $this->assertGreaterThan(100, $checked);
    }

    public function test_unassigned_clinic_user_is_listed_without_assuming_a_clinic(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $unassigned = User::factory()->create([
            'scope' => 'clinic',
            'username' => 'naimullah',
            'name' => 'naim',
        ]);

        $this->actingAs($this->owner)->get(self::URL)
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.id', $unassigned->id)
                ->where('accounts.data.0.memberships', [])
                ->where('accounts.data.0.clinic_name', null)
                ->where('accounts.data.0.branch_code', null)
                ->where('accounts.data.0.system_role', null));
    }

    public function test_clinic_listing_includes_membership_role_branch_and_filters(): void
    {
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->ensureClinic(50);
        DB::table('countries')->insertOrIgnore([
            'iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true,
        ]);
        DB::table('currencies')->insertOrIgnore([
            'code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true,
        ]);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 50, 'country_code' => 'AF', 'legal_name' => 'Test clinic',
            'registration_number' => '50', 'registration_status' => 'registered',
            'registered_at' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main',
            'is_main_branch' => true, 'status' => 'active',
            'legal_entity_id' => $entity,
            'country_iso2' => 'AF', 'currency_code' => 'AFN',
            'time_zone' => 'Asia/Kabul', 'default_locale_code' => 'en',
        ]);
        $super = User::factory()->create(['scope' => 'clinic', 'name' => 'Clinic Super Administrator']);
        $sub = User::factory()->create(['scope' => 'clinic', 'name' => 'Clinic Sub Administrator']);
        $membershipSuper = DB::table('user_branch_memberships')->insertGetId([
            'user_id' => $super->id, 'clinic_id' => 50, 'branch_id' => $branch,
            'status' => 'active', 'is_primary' => true,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'),
        ]);
        $membershipSub = DB::table('user_branch_memberships')->insertGetId([
            'user_id' => $sub->id, 'clinic_id' => 50, 'branch_id' => $branch,
            'status' => 'active', 'is_primary' => true,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'),
        ]);
        $superRole = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        $subRole = DB::table('roles')->where('code', 'clinic_sub_admin')->value('id');
        DB::table('user_branch_roles')->insert([
            ['membership_id' => $membershipSuper, 'role_id' => $superRole, 'assigned_at' => now(), 'assigned_by' => $this->owner->id],
            ['membership_id' => $membershipSub, 'role_id' => $subRole, 'assigned_at' => now(), 'assigned_by' => $this->owner->id],
        ]);

        $secondBranch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second',
        ]);
        $secondMembership = DB::table('user_branch_memberships')->insertGetId([
            'user_id' => $super->id, 'clinic_id' => 50, 'branch_id' => $secondBranch,
            'status' => 'suspended', 'is_primary' => false,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'),
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $secondMembership, 'role_id' => $subRole,
            'assigned_at' => now(), 'assigned_by' => $this->owner->id,
        ]);

        $this->actingAs($this->owner)->get(self::URL.'?clinic_id=50&branch_id='.$secondBranch.'&role=clinic_admin')
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));

        $this->actingAs($this->owner)->get(self::URL.'?clinic_id=50&branch_id='.$branch.'&role=clinic_admin')
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts.data', 1)
                ->where('accounts.data.0.id', $super->id)
                ->where('accounts.data.0.branch_code', 'MAIN')
                ->where('accounts.data.0.system_role', 'clinic_admin')
                ->where('accounts.data.0.membership_status', 'active')
                ->has('accounts.data.0.memberships', 2)
                ->where('accounts.data.0.memberships.1.membership_status', 'suspended')
                ->where('accounts.data.0.memberships.1.roles', ['clinic_sub_admin'])
                ->where('accounts.data.0.memberships.1.roles_url', "/platform/tenants/clinics/50/branches/{$secondBranch}/memberships/{$secondMembership}/roles"));

        $this->getJson(self::URL.'?role=unknown&clinic_id=999999&branch_id=999999&sort=unknown&direction=unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role', 'clinic_id', 'branch_id', 'sort', 'direction']);
    }

    public function test_an_account_belongs_to_one_clinic(): void
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $first = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'ONE', 'name' => 'One']);
        $payload = ['user_id' => $user->id, 'starts_at' => '2040-01-01T00:00', 'ends_at' => null, 'is_primary' => false];

        $this->actingAs($this->owner)->post("/platform/tenants/clinics/50/branches/{$first}/memberships", $payload)->assertSessionHasNoErrors();
        $url = "/platform/tenants/clinics/51/branches/{$other}/memberships";
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('users', 0));
        $this->post($url, $payload)->assertSessionHasErrors('user_id');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('accounts.data.0.clinic_name', 'Test clinic 50'));

        // Revoking does not free the account for another clinic, and the database agrees.
        DB::table('user_branch_memberships')->update(['status' => 'revoked']);
        $this->post($url, $payload)->assertSessionHasErrors('user_id');
        $this->expectException(QueryException::class);
        DB::table('user_branch_memberships')->insert(['clinic_id' => 51, 'branch_id' => $other, 'user_id' => $user->id,
            'starts_at' => '2041-01-01 00:00:00', 'status' => 'active', 'is_primary' => false]);
    }

    /** @param array<string, mixed> $override */
    private function payload(array $override = []): array
    {
        return [...['username' => 'zahra', 'name' => 'Zahra', 'email' => 'zahra@example.test',
            'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!'], ...$override];
    }
}
