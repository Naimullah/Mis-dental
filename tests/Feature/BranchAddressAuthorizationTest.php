<?php

namespace Tests\Feature;

use App\Http\Requests\SaveBranchAddressRequest;
use App\Models\Permission;
use App\Models\User;
use App\Services\Clinics\BranchAddressService;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BranchAddressAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_platform_role_permissions_are_enforced(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $view = Permission::VIEW_BRANCH_ADDRESSES;
        $manage = Permission::MANAGE_BRANCH_ADDRESSES;
        $this->assertTrue(Gate::has([$view, $manage]));
        foreach ([$view, $manage] as $code) {
            $this->assertDatabaseHas('permissions', ['code' => $code, 'sensitivity' => 'high']);
            $this->assertFalse(Gate::allows($code));
        }
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);

        foreach ([
            [$owner, true, true],
            [$this->grant($view), true, false],
            [$this->grant($manage), true, true],
            [User::factory()->create(), false, false],
            [$this->grant($manage, ['is_active' => false]), false, false],
            [$this->grant($manage, ['scope' => 'clinic']), false, false],
            [new User, false, false],
        ] as [$user, $canView, $canManage]) {
            $this->assertSame($canView, $user->can($view));
            $this->assertSame($canManage, $user->can($manage));
        }
    }

    public function test_service_rejects_an_unauthorized_actor_before_loading_the_branch(): void
    {
        $this->expectException(HttpException::class);
        app(BranchAddressService::class)->create(new User, 1, 1, []);
    }

    public function test_request_requires_an_authenticated_manager(): void
    {
        $request = new SaveBranchAddressRequest;
        $this->assertFalse($request->authorize());
    }

    private function grant(string $code, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $role = DB::table('roles')->insertGetId([
            'scope' => 'platform', 'code' => 'branch_reader_'.$user->id,
            'name' => 'Branch address reader', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', $code)->sole()->id]);
        $assign = fn () => DB::table('user_roles')->insert(['role_id' => $role, 'user_id' => $user->id, 'assigned_at' => now()]);
        if ($user->scope === 'platform') {
            $assign();
        } else {
            // A clinic user cannot hold a platform role at all.
            try {
                DB::transaction($assign);
                $this->fail('A mixed-scope assignment was stored.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        return $user;
    }
}
