<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
        $this->get(self::URL.'?q=zahra&status=active')->assertInertia(fn (Assert $page) => $page
            ->has('accounts.data', 1)->where('accounts.data.0.name', 'Zahra N')->where('accounts.data.0.clinic_name', null)
            ->missing('accounts.data.0.password'));
        $this->patch(self::URL."/{$account->id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($account->fresh()->is_active);
        foreach (['created', 'updated', 'deactivated'] as $event) {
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
