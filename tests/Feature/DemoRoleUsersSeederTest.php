<?php

namespace Tests\Feature;

use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\Access\DemoRoleUsersSeeder;
use Database\Seeders\Clinics\ClinicStructureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoRoleUsersSeederTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Shared-Demo-Password1!';

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        config([
            'audit.key' => 'demo-seeder-test-key',
            'role-permissions.owner_user_id' => $owner->id,
            'accounts.maintainer_ids' => [(string) $owner->id],
            'admin-seeders.demo_users_password' => self::PASSWORD,
        ]);
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->seed(ClinicStructureSeeder::class);
    }

    public function test_herat_admin_uses_shared_demo_password_on_create_and_reseed(): void
    {
        $this->seed(DemoRoleUsersSeeder::class);

        $heratAdmin = User::query()->where('email', 'herat.admin@example.test')->sole();
        $this->assertSame('herat_admin', $heratAdmin->username);
        $this->assertTrue(Hash::check(self::PASSWORD, $heratAdmin->password));
        $this->assertDatabaseHas('user_branch_roles', [
            'membership_id' => DB::table('user_branch_memberships')->where('user_id', $heratAdmin->id)->value('id'),
            'role_id' => DB::table('roles')->where(['code' => 'clinic_admin', 'scope' => 'clinic'])->value('id'),
        ]);

        $heratAdmin->forceFill([
            'password' => 'Different-Password2!',
            'password_change_required' => true,
        ])->saveOrFail();
        $this->seed(DemoRoleUsersSeeder::class);

        $this->assertTrue(Hash::check(self::PASSWORD, $heratAdmin->fresh()->password));
        $this->assertFalse($heratAdmin->fresh()->password_change_required);
        $this->assertDatabaseCount('users', 7);
    }
}
