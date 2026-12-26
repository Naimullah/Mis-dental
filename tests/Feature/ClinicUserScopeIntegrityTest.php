<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClinicUserScopeIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_03_010000_protect_linked_clinic_user_scope.php';

    private const CONSTRAINT = 'Clinic user scope is protected by existing relationships.';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());

        $connection = DB::connection();
        $this->assertSame('sqlite', $connection->getDriverName());
        $this->assertSame(':memory:', $connection->getDatabaseName());
        $this->assertEmpty($connection->getConfig('read'));
        $this->assertEmpty($connection->getConfig('write'));

        $databases = $connection->select('PRAGMA database_list');
        $this->assertCount(1, $databases);
        $this->assertSame('main', $databases[0]->name);
        $this->assertSame('', $databases[0]->file);
        $this->assertSame(1, (int) $connection->scalar('PRAGMA foreign_keys'));
    }

    public static function linkedAccounts(): array
    {
        return [
            'employee only' => [true, null],
            'membership only' => [false, 'current'],
            'both relationships' => [true, 'current'],
            'expired membership' => [false, 'expired'],
            'revoked membership' => [false, 'revoked'],
        ];
    }

    #[DataProvider('linkedAccounts')]
    public function test_linked_clinic_scope_cannot_change_and_records_are_preserved(
        bool $linkEmployee,
        ?string $membership,
    ): void {
        $this->travelTo(now()->setDate(2026, 12, 3));

        $user = User::factory()->create(['scope' => 'clinic']);
        $this->ensureClinic(50);

        if ($linkEmployee) {
            $this->linkEmployee($user);
        }

        if ($membership !== null) {
            $this->linkMembership($user, $membership);
        }

        $before = $this->accountSnapshot($user);
        $accounts = DB::table('users')->where('id', $user->id);

        $this->assertRejected(
            fn () => $accounts->update(['scope' => 'platform']),
            self::CONSTRAINT,
        );

        $this->assertSame('clinic', $user->fresh()->scope);
        $this->assertEquals($before, $this->accountSnapshot($user));

        $accounts->update(['name' => 'Updated clinic account']);
        $this->assertSame('Updated clinic account', $user->fresh()->name);
        $this->assertSame('clinic', $user->fresh()->scope);
        $this->assertEquals(
            $before['employees'],
            $this->accountSnapshot($user)['employees'],
        );
        $this->assertEquals(
            $before['memberships'],
            $this->accountSnapshot($user)['memberships'],
        );
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_rollback_removes_only_the_new_guard_and_preserves_existing_data(): void
    {
        $clinic = User::factory()->create(['scope' => 'clinic']);
        $platform = User::factory()->create(['scope' => 'platform']);
        $this->ensureClinic(50);
        $this->linkEmployee($clinic);
        $this->linkMembership($clinic, 'current');

        $roleId = DB::table('roles')->insertGetId([
            'code' => 'scope_integrity_role',
            'name' => 'Scope integrity role',
            'scope' => 'platform',
            'is_system' => false,
        ]);
        $assignment = ['user_id' => $platform->id, 'role_id' => $roleId];
        DB::table('user_roles')->insert($assignment + ['assigned_at' => now()]);

        $platformScopeUpdate = fn () => DB::table('users')
            ->where('id', $platform->id)->update(['scope' => 'clinic']);
        $this->assertRejected($platformScopeUpdate, 'User role scopes do not match');

        $before = $this->accountSnapshot($clinic);
        $platformBefore = $this->accountSnapshot($platform);
        $triggers = DB::table('sqlite_schema')->where('type', 'trigger')->orderBy('name');
        $installed = $triggers->pluck('name')->all();
        $this->assertContains('users_linked_clinic_scope_guard', $installed);

        $migration = require database_path('migrations/users/'.self::MIGRATION);
        $migration->down();

        $this->assertSame(
            array_values(array_diff($installed, ['users_linked_clinic_scope_guard'])),
            $triggers->pluck('name')->all(),
        );
        $this->assertRejected($platformScopeUpdate, 'User role scopes do not match');

        $migration->up();

        $this->assertSame($installed, $triggers->pluck('name')->all());
        $this->assertEquals($before, $this->accountSnapshot($clinic));
        $this->assertEquals($platformBefore, $this->accountSnapshot($platform));
        $this->assertDatabaseHas('user_roles', $assignment);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    private function linkEmployee(User $user): void
    {
        $departmentId = DB::table('departments')->insertGetId([
            'clinic_id' => 50, 'name' => 'Scope test department',
        ]);
        $positionId = DB::table('positions')->insertGetId([
            'clinic_id' => 50, 'department_id' => $departmentId, 'title' => 'Scope test position',
        ]);

        DB::table('employees')->insert([
            'clinic_id' => 50,
            'employee_no' => 'SCOPE-1',
            'user_id' => $user->id,
            'department_id' => $departmentId,
            'position_id' => $positionId,
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'hire_date' => '2025-01-01',
            'employment_type' => 'permanent',
            'status' => 'active',
        ]);
    }

    private function linkMembership(User $user, string $membership): void
    {
        $branchId = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50,
            'code' => 'SCOPE',
            'name' => 'Scope test branch',
            'time_zone' => 'Asia/Kabul',
        ]);

        DB::table('user_branch_memberships')->insert([
            'clinic_id' => 50,
            'user_id' => $user->id,
            'branch_id' => $branchId,
            'starts_at' => '2025-01-01 00:00:00',
            'ends_at' => $membership === 'expired' ? '2025-02-01 00:00:00' : null,
            'status' => $membership === 'revoked' ? 'revoked' : 'active',
            'is_primary' => false,
        ]);
    }

    private function accountSnapshot(User $user): array
    {
        return [
            'user' => DB::table('users')->where('id', $user->id)->sole(),
            'employees' => DB::table('employees')->where('user_id', $user->id)->orderBy('id')->get()->all(),
            'memberships' => DB::table('user_branch_memberships')->where('user_id', $user->id)->orderBy('id')->get()->all(),
        ];
    }

    private function assertRejected(callable $write, string $message): void
    {
        try {
            DB::transaction($write);
            $this->fail('The database accepted an incompatible scope change.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}