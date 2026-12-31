<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubscriptionPlanTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/subscription-plans';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_plan_lifecycle_is_validated_audited_and_searchable(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        $this->post(self::URL, ['code' => 'service-pro', 'name' => 'Service Pro', 'clinic_id' => 1])->assertSessionHasErrors('clinic_id');
        $this->post(self::URL, ['code' => ' service-pro ', 'name' => ' Service Pro '])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'Service-Pro', 'name' => 'Duplicate'])->assertSessionHasErrors('code');
        $plan = SubscriptionPlan::query()->sole();
        $url = self::URL.'/'.$plan->id;
        $this->assertSame(['SERVICE-PRO', 'Service Pro', 'draft'], [$plan->code, $plan->name, $plan->status->value]);
        $this->put($url, ['code' => 'WRONG', 'name' => 'New name'])->assertSessionHasErrors('code');
        $this->put($url, ['name' => 'Service Plus'])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['status' => 'active'])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['status' => 'active'])->assertSessionHasNoErrors();
        $this->get(self::URL.'?status=active&q=plus&sort=name')->assertInertia(fn (Assert $page) => $page
            ->component('platform/subscription-plans/index')->has('plans.data', 1)->where('plans.data.0.name', 'Service Plus'));
        $this->getJson(self::URL.'?sort=clinic_id')->assertUnprocessable();
        $this->patch($url.'/status', ['status' => 'retired'])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['status' => 'active'])->assertSessionHasErrors('status');
        $this->put($url, ['name' => 'Unavailable'])->assertSessionHasErrors('name');
        $this->delete($url)->assertMethodNotAllowed();
        foreach (['created', 'renamed', 'activated', 'retired'] as $event) {
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'subscription_plan.'.$event)->where('entity_id', (string) $plan->id)->count());
        }
    }

    public function test_platform_edit_and_lifecycle_permissions_are_independent(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $role = DB::table('roles')->insertGetId(['code' => 'plan_editor', 'name' => 'Plan editor', 'scope' => 'platform', 'is_system' => false]);
        $grant = fn (string $code) => DB::table('role_permissions')->insert([
            'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        $grant(Permission::VIEW_SUBSCRIPTION_PLANS);
        $data = ['code' => 'BASIC', 'name' => 'Basic'];
        $this->actingAs($clinicUser)->get(self::URL)->assertForbidden();
        $this->post(self::URL, $data)->assertForbidden();
        $this->actingAs($user)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
        $this->post(self::URL, $data)->assertForbidden();

        $grant(Permission::EDIT_SUBSCRIPTION_PLANS);
        $this->post(self::URL, $data)->assertSessionHasNoErrors();
        $plan = SubscriptionPlan::query()->sole();
        $this->patch(self::URL.'/'.$plan->id.'/status', ['status' => 'active'])->assertForbidden();
        DB::table('role_permissions')->where('role_id', $role)->delete();
        $grant(Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canEdit', false)->where('canChangeStatus', true));
        $this->patch(self::URL.'/'.$plan->id.'/status', ['status' => 'active'])->assertSessionHasNoErrors();
        $this->put(self::URL.'/'.$plan->id, ['name' => 'Changed'])->assertForbidden();
    }

    public function test_database_preserves_identity_and_terminal_lifecycle(): void
    {
        $table = DB::table('subscription_plans');
        $data = ['code' => 'CORE', 'name' => 'Core'];
        $id = $table->insertGetId($data);
        foreach ([
            fn () => $table->insert($data),
            fn () => $table->insert([...$data, 'code' => 'bad']),
            fn () => $table->insert([...$data, 'code' => 'OTHER', 'status' => 'active']),
            fn () => (clone $table)->where('id', $id)->update(['code' => 'CHANGED']),
            fn () => (clone $table)->where('id', $id)->delete(),
        ] as $operation) {
            $this->rejects($operation);
        }
        (clone $table)->where('id', $id)->update(['status' => 'active']);
        $this->rejects(fn () => (clone $table)->where('id', $id)->update(['status' => 'draft']));
        (clone $table)->where('id', $id)->update(['status' => 'retired']);
        $this->rejects(fn () => (clone $table)->where('id', $id)->update(['status' => 'active']));
        $this->rejects(fn () => (clone $table)->where('id', $id)->update(['name' => 'Changed']));
    }

    public function test_widened_code_and_name_limits_are_applied(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);

        $code = str_repeat('A', 40);
        $name = str_repeat('N', 180);
        $this->post(self::URL, ['code' => $code, 'name' => $name])->assertSessionHasNoErrors();

        $this->post(self::URL, [
            'code' => str_repeat('B', 41),
            'name' => 'Too long code',
        ])->assertSessionHasErrors('code');
        $this->post(self::URL, [
            'code' => 'VALID',
            'name' => str_repeat('N', 181),
        ])->assertSessionHasErrors('name');
    }

    private function rejects(callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The database accepted an invalid plan change.');
        } catch (QueryException) {
            $this->assertDatabaseCount('subscription_plans', 1);
        }
    }
}
