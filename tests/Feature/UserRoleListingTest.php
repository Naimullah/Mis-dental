<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** P03.06 listing: search, sort and page size for user-role assignments. */
class UserRoleListingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/user-roles';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();

        $owner = User::factory()->create(['name' => 'Owner']);
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);

        $support = $this->role('support_desk', 'Support desk');
        $auditor = $this->role('auditor', 'Auditor');
        $this->assign(User::factory()->create(['name' => 'Zahra Ahmadi', 'username' => 'zahra']), $support, '2026-11-01 08:00:00');
        $this->assign(User::factory()->create(['name' => 'Bashir Noori', 'username' => 'bashir']), $auditor, '2026-11-03 08:00:00');
        $this->assign(User::factory()->create(['name' => 'Karim 50%_off', 'username' => 'karim']), $support, '2026-11-02 08:00:00');
    }

    public function test_defaults_newest_first_and_echoes_filters(): void
    {
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assignments.total', 3)
            ->where('assignments.data.0.username', 'bashir')
            ->where('assignments.data.2.username', 'zahra')
            ->where('filters', ['role_id' => '', 'q' => '', 'sort' => 'assigned_at', 'dir' => 'desc', 'per_page' => 25]));
    }

    public function test_legacy_scope_filter_does_not_hide_platform_assignments(): void
    {
        $this->get(self::URL.'?scope=clinic')->assertInertia(fn (Assert $page) => $page
            ->where('assignments.total', 3)->missing('filters.scope'));
    }

    public function test_search_matches_user_and_role_and_treats_wildcards_literally(): void
    {
        $this->get(self::URL.'?q=ZAHRA')->assertInertia(fn (Assert $page) => $page
            ->where('assignments.total', 1)->where('assignments.data.0.username', 'zahra'));
        $this->get(self::URL.'?q=noori')->assertInertia(fn (Assert $page) => $page->where('assignments.total', 1));
        $this->get(self::URL.'?q=support')->assertInertia(fn (Assert $page) => $page->where('assignments.total', 2));
        $this->get(self::URL.'?q=audit')->assertInertia(fn (Assert $page) => $page->where('assignments.total', 1));
        $this->get(self::URL.'?q=%25_')->assertInertia(fn (Assert $page) => $page
            ->where('assignments.total', 1)->where('assignments.data.0.username', 'karim'));
    }

    public function test_sort_by_user_and_role_and_page_size(): void
    {
        $this->get(self::URL.'?sort=user')->assertInertia(fn (Assert $page) => $page
            ->where('filters.dir', 'asc')
            ->where('assignments.data.0.username', 'bashir')
            ->where('assignments.data.2.username', 'zahra'));
        $this->get(self::URL.'?sort=user&dir=desc')->assertInertia(fn (Assert $page) => $page
            ->where('assignments.data.0.username', 'zahra'));
        $this->get(self::URL.'?sort=role')->assertInertia(fn (Assert $page) => $page
            ->where('assignments.data.0.role_name', 'Auditor'));
        $this->get(self::URL.'?per_page=10')->assertInertia(fn (Assert $page) => $page
            ->where('filters.per_page', 10)->where('assignments.per_page', 10));

        foreach (['sort=password', 'dir=up', 'per_page=7'] as $invalid) {
            $this->get(self::URL.'?'.$invalid)->assertSessionHasErrors();
        }
    }

    private function role(string $code, string $name): int
    {
        return DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => $code, 'name' => $name, 'scope' => 'platform', 'is_system' => false,
        ]);
    }

    private function assign(User $user, int $roleId, string $at): void
    {
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => $at]);
    }
}
