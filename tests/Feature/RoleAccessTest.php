<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** P03.04: separate view, create and update abilities, default deny. */
class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/roles';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        app(PermissionCatalog::class)->sync(true);
    }

    /** @return array<string, array{?string, bool, bool, bool}> */
    public static function grants(): array
    {
        return [
            'none' => [null, false, false, false],
            'view' => [Permission::VIEW_ROLES, true, false, false],
            'create' => [Permission::CREATE_ROLES, true, true, false],
            'update' => [Permission::UPDATE_ROLES, true, false, true],
            'manage' => [Permission::MANAGE_ROLES, true, true, true],
        ];
    }

    #[DataProvider('grants')]
    public function test_each_grant_allows_only_its_own_actions(?string $code, bool $view, bool $create, bool $update): void
    {
        $role = Role::factory()->create(['name' => 'Before']);
        $actor = $this->actor('platform', $code);
        $this->actingAs($actor);

        $response = $this->get(self::URL);
        $view
            ? $response->assertInertia(fn (Assert $page) => $page
                ->where('abilities.create', $create)->where('abilities.update', $update)->where('can.viewRoles', true))
            : $response->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));

        $stored = $this->post(self::URL, ['code' => 'new_role', 'name' => 'New', 'scope' => 'platform']);
        $create ? $stored->assertSessionHasNoErrors() : $stored->assertForbidden();
        $this->assertSame($create, Role::query()->where('code', 'new_role')->exists());

        $renamed = $this->put(self::URL."/{$role->id}", ['name' => 'After']);
        $update ? $renamed->assertSessionHasNoErrors() : $renamed->assertForbidden();
        $this->assertSame($update ? 'After' : 'Before', $role->fresh()->name);

        $refused = (int) ! $create + (int) ! $update;
        $this->assertSame($refused, DB::table('audit_logs')->where('result', '<>', 'success')->where('action', 'like', 'role.%')->count());
        if (! $create) {
            try {
                app(RoleService::class)->create($actor, ['code' => 'direct', 'name' => 'Direct', 'scope' => 'platform']);
                $this->fail('A direct service call must be refused.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_a_clinic_account_is_refused_even_with_a_clinic_role_grant(): void
    {
        $this->actingAs($this->actor('clinic', null))->get(self::URL)->assertForbidden();
        $this->post(self::URL, ['code' => 'mine', 'name' => 'Mine', 'scope' => 'platform'])->assertForbidden();
    }

    public function test_a_malformed_request_is_refused_and_audited(): void
    {
        $this->actingAs($this->actor('platform', Permission::MANAGE_ROLES))
            ->post(self::URL, ['code' => ['x'], 'name' => 'Name', 'scope' => 'platform'])->assertSessionHasErrors('code');
        $this->assertSame(1, DB::table('audit_logs')->where('result', '<>', 'success')->where('action', 'like', 'role.%')->count());
    }

    public function test_search_finds_names_with_non_ascii_capitals(): void
    {
        $role = Role::factory()->create(['name' => 'Équipe']);

        $this->actingAs($this->actor('platform', Permission::VIEW_ROLES))->get(self::URL.'?q='.urlencode('Équ'))
            ->assertInertia(fn (Assert $page) => $page->has('roles.data', 1)->where('roles.data.0.id', $role->id));
    }

    private function actor(string $scope, ?string $code): User
    {
        $user = User::factory()->create(['scope' => $scope]);
        if ($code !== null) {
            $role = Role::factory()->create(['code' => 'grant_holder']);
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            ]);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role->id, 'assigned_at' => now()]);
        }

        return $user;
    }
}
