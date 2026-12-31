<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Subscriptions\PlanEntitlement;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PlanEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private int $plan;

    private string $url;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['plan_features' => [
            'fixture_quota' => ['label' => 'Fixture quota', 'quota' => true],
            'fixture_toggle' => ['label' => 'Fixture toggle', 'quota' => false],
        ]]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->plan = DB::table('subscription_plans')->insertGetId(['code' => 'TEST', 'name' => 'Test']);
        $this->url = '/platform/subscription-plans/'.$this->plan.'/entitlements';
    }

    public function test_draft_management_distinguishes_zero_unlimited_and_disabled(): void
    {
        $this->actingAs($this->owner);
        $input = ['feature_code' => 'fixture_quota', 'enabled' => true, 'limit_value' => 0];
        $this->put($this->url, $input)->assertSessionHasNoErrors();
        $this->get($this->url.'?q=quota&state=enabled&sort=limit_value')->assertInertia(fn (Assert $page) => $page
            ->component('platform/subscription-plans/entitlements/index')->has('entitlements.data', 1)
            ->where('entitlements.data.0.limit_value', 0));
        $this->put($this->url, [...$input, 'limit_value' => null])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('plan_entitlements', ['plan_id' => $this->plan, 'enabled' => true, 'limit_value' => null]);
        $this->put($this->url, [...$input, 'enabled' => false])->assertSessionHasErrors('limit_value');
        $this->put($this->url, [...$input, 'feature_code' => 'fixture_toggle'])->assertSessionHasErrors('limit_value');
        $this->put($this->url, [...$input, 'feature_code' => 'unknown'])->assertSessionHasErrors('feature_code');
        $this->put($this->url, [...$input, 'plan_id' => 8])->assertSessionHasErrors('plan_id');
        $this->put($this->url, [...$input, 'enabled' => false, 'limit_value' => null])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('plan_entitlements', ['plan_id' => $this->plan, 'enabled' => false]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'plan_entitlement.created')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'plan_entitlement.updated')->count());
        DB::table('subscription_plans')->where('id', $this->plan)->update(['status' => 'active']);
        $this->put($this->url, $input)->assertSessionHasErrors('feature_code');
    }

    public function test_view_and_manage_are_platform_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $reader = User::factory()->create();
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($clinicUser)->get($this->url)->assertForbidden();
        $role = DB::table('roles')->insertGetId(['code' => 'entitlement_reader', 'name' => 'Entitlement reader', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert([
            'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_PLAN_ENTITLEMENTS)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $reader->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($reader)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->put($this->url, ['feature_code' => 'fixture_toggle', 'enabled' => true])->assertForbidden();
    }

    public function test_database_enforces_identity_limit_and_published_freeze(): void
    {
        $table = DB::table('plan_entitlements');
        $row = ['plan_id' => $this->plan, 'feature_code' => 'fixture_quota', 'enabled' => true, 'limit_value' => 0];
        $id = $table->insertGetId($row);
        foreach ([
            fn () => $table->insert($row),
            fn () => $table->insert([...$row, 'plan_id' => 999]),
            fn () => (clone $table)->where('id', $id)->update(['limit_value' => -1]),
            fn () => (clone $table)->where('id', $id)->update(['enabled' => false]),
            fn () => (clone $table)->where('id', $id)->update(['feature_code' => 'changed']),
        ] as $operation) {
            $this->rejects($operation);
        }
        DB::table('subscription_plans')->where('id', $this->plan)->update(['status' => 'active']);
        $this->rejects(fn () => (clone $table)->where('id', $id)->update(['limit_value' => 5]));
        $this->rejects(fn () => (clone $table)->where('id', $id)->delete());
        $this->rejects(fn () => $table->insert([...$row, 'feature_code' => 'other']));
    }

    public function test_factory_builds_a_valid_draft_plan_entitlement(): void
    {
        PlanEntitlement::factory()->count(2)->state(['plan_id' => $this->plan])->create();

        $this->assertDatabaseCount('plan_entitlements', 2);
    }

    private function rejects(callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The database accepted an invalid entitlement change.');
        } catch (QueryException) {
            $this->assertDatabaseCount('plan_entitlements', 1);
        }
    }
}
