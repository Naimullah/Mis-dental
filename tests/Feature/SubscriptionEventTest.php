<?php

namespace Tests\Feature;

use App\Models\Subscriptions\ClinicSubscription;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubscriptionEventTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/subscriptions';

    private User $owner;

    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->travelTo(now()->setDate(2030, 1, 1)->startOfDay());
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->plan = DB::table('subscription_plans')->insertGetId(['code' => 'START', 'name' => 'Start']);
        DB::table('subscription_plans')->update(['status' => 'active']);
    }

    public function test_each_change_writes_one_accurate_event(): void
    {
        $this->actingAs($this->owner);
        $id = $this->assign();
        $this->patch(self::URL."/{$id}/renewal", ['auto_renew' => true])->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/renewal", ['auto_renew' => true])->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/cancel", ['reason' => 'Ordered by mistake'])->assertSessionHasNoErrors();

        $events = DB::table('subscription_events')->orderBy('id')->get(['event_type', 'old_status', 'new_status', 'reason', 'actor_user_id'])
            ->map(fn (object $row): array => array_values((array) $row))->all();
        $this->assertEquals([
            ['assigned', null, 'confirmed', null, $this->owner->id],
            ['renewal_changed', 'confirmed', 'confirmed', null, $this->owner->id],
            ['cancelled', 'confirmed', 'cancelled', 'Ordered by mistake', $this->owner->id],
        ], $events);
    }

    public function test_a_transition_needs_a_reason_and_a_failed_change_leaves_no_event(): void
    {
        $this->actingAs($this->owner);
        $id = $this->assign();
        $this->travelTo(now()->setDate(2030, 1, 3));
        $next = ['plan_id' => $this->plan, 'replace_id' => $id, 'starts_at' => '2030-01-10T00:00', 'expires_at' => '2030-03-01T00:00'];

        $this->post(self::URL, $next)->assertSessionHasErrors('reason');
        $this->patch(self::URL."/{$id}/cancel", ['reason' => 'Too late'])->assertSessionHasErrors('status');
        $this->assertDatabaseCount('subscription_events', 1);

        $this->post(self::URL, [...$next, 'reason' => 'Upgrade'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('subscription_events', ['clinic_subscription_id' => $id, 'event_type' => 'transitioned', 'reason' => 'Upgrade']);
        $this->assertDatabaseCount('subscription_events', 3);
    }

    public function test_history_is_scoped_permissioned_and_filtered(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $this->actingAs($this->owner);
        $id = $this->assign();
        $url = self::URL."/{$id}/events";

        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('events.data', 1)->where('events.data.0.actor_name', $this->owner->name));
        $this->get($url.'?type=cancelled')->assertInertia(fn (Assert $page) => $page->has('events.data', 0));
        $this->get($url.'?from=2030-01-01&to=2030-01-01')->assertInertia(fn (Assert $page) => $page->has('events.data', 1));
        $this->getJson($url.'?sort=actor_user_id')->assertUnprocessable();
        $this->get(str_replace('clinics/50', 'clinics/51', $url))->assertNotFound();
        $this->post($url)->assertMethodNotAllowed();

        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'term_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_CLINIC_SUBSCRIPTIONS)->value('id')]);
        // Seeing subscriptions alone does not show their history.
        $this->actingAs($user)->get($url)->assertForbidden();

        $this->actingAs($this->owner)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('password');
    }

    public function test_database_keeps_events_append_only(): void
    {
        $this->actingAs($this->owner);
        $this->assign();

        foreach ([
            fn () => DB::table('subscription_events')->update(['reason' => 'Changed']),
            fn () => DB::table('subscription_events')->delete(),
            fn () => DB::table('subscription_events')->insert([...(array) DB::table('subscription_events')->first(), 'id' => null, 'event_type' => 'cancelled']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted a bad event write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('subscription_events', 1);
            }
        }
    }

    private function assign(): int
    {
        $this->post(self::URL, ['plan_id' => $this->plan, 'starts_at' => '2030-01-02T00:00', 'expires_at' => '2030-02-01T00:00'])
            ->assertSessionHasNoErrors();

        return ClinicSubscription::query()->sole()->id;
    }
}
