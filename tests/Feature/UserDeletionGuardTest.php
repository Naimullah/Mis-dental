<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class UserDeletionGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_physical_deletion_is_refused_and_cascading_records_survive(): void
    {
        $user = User::factory()->create(['scope' => 'platform']);
        $role = DB::table('roles')->insertGetId([
            'code' => 'guard_probe', 'name' => 'Guard probe', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('passkeys')->insert([
            'user_id' => $user->id, 'name' => 'Key', 'credential_id' => 'guard-key', 'credential' => '{}',
        ]);

        $this->assertRejected(fn () => $user->delete(), 'User accounts cannot be deleted');
        $this->assertRejected(fn () => DB::table('users')->delete(), 'User accounts cannot be deleted');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_id' => $role]);
        $this->assertDatabaseHas('passkeys', ['user_id' => $user->id]);
    }

    public function test_replacement_writes_cannot_remove_an_account(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $before = DB::table('users')->orderBy('id')->get()->toArray();
        $insert = 'INSERT OR REPLACE INTO users (id, name, username, email, password) VALUES (?, ?, ?, ?, ?)';

        foreach ([
            'id' => [$first->id, 'x', 'other', 'other@example.test', 'x'],
            'username' => [null, 'x', $first->username, 'other@example.test', 'x'],
            'email' => [null, 'x', 'other', $first->email, 'x'],
        ] as $column => $values) {
            $this->assertRejected(fn () => DB::statement($insert, $values), "UNIQUE constraint failed: users.{$column}");
        }
        foreach (['id', 'username', 'email'] as $column) {
            $this->assertRejected(
                fn () => DB::statement("UPDATE OR REPLACE users SET {$column} = ? WHERE id = ?", [$first->{$column}, $second->id]),
                "UNIQUE constraint failed: users.{$column}",
            );
        }

        $this->assertEquals($before, DB::table('users')->orderBy('id')->get()->toArray());
    }

    public function test_duplicates_keep_their_exception_type_and_ordinary_updates_work(): void
    {
        $user = User::factory()->create();

        try {
            User::factory()->create(['email' => $user->email]);
            $this->fail('A duplicate email was accepted.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $user->forceFill(['username' => $user->username, 'email' => $user->email, 'name' => 'Renamed', 'is_active' => false])->save();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Renamed', 'is_active' => false]);
    }

    public function test_account_maintenance_offers_no_delete_route(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('DELETE', $route->methods(), true))
            ->map(fn ($route) => $route->uri());

        $this->assertCount(0, $uris->filter(
            fn (string $uri) => str_starts_with($uri, 'platform/security/users') || str_starts_with($uri, 'platform/tenants/clinic-users'),
        ));
    }

    public function test_guard_rolls_back_and_reapplies_without_touching_records(): void
    {
        $user = User::factory()->create();
        $migration = require database_path('migrations/users/2026_12_03_020000_protect_users_from_deletion.php');
        $triggers = fn (): array => DB::table('sqlite_master')->where('type', 'trigger')->orderBy('name')->pluck('sql', 'name')->all();
        $original = $triggers();

        $migration->down();
        $this->assertSame(
            ['users_prevent_deletion', 'users_prevent_insert_replacement', 'users_prevent_update_replacement'],
            array_keys(array_diff_key($original, $triggers())),
        );
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $migration->up();
        $this->assertSame($original, $triggers());
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    private function assertRejected(Closure $operation, string $message): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The database accepted a prohibited write.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
