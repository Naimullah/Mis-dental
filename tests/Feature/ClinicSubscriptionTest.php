<?php

namespace Tests\Feature;

use App\Models\Subscriptions\ClinicSubscription;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/subscriptions';

    private int $plan;

    private int $nextPlan;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2030, 1, 1)->startOfDay());
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->plan = DB::table('subscription_plans')->insertGetId(['code' => 'START', 'name' => 'Start']);
        $this->nextPlan = DB::table('subscription_plans')->insertGetId(['code' => 'NEXT', 'name' => 'Next']);
        DB::table('subscription_plans')->update(['status' => 'active']);
    }

    private function input(array $changes = []): array
    {
        return [...['plan_id' => $this->plan, 'starts_at' => '2030-01-02T00:00', 'expires_at' => '2030-02-01T00:00',
            'grace_until' => '2030-02-10T00:00'], ...$changes];
    }

    public function test_successor_is_atomic_and_preserves_history_and_utc_boundaries(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $first = ClinicSubscription::query()->sole();
        $this->assertFalse($first->auto_renew);
        $this->assertSame('2030-01-02T00:00:00+00:00', $first->starts_at->utc()->toIso8601String());
        $this->post(self::URL, $this->input(['starts_at' => '2030-01-03T00:00']))->assertSessionHasErrors('starts_at');
        $this->travelTo(now()->setDate(2030, 1, 3));
        $this->post(self::URL, $this->input(['plan_id' => $this->nextPlan, 'replace_id' => $first->id, 'reason' => 'Upgrade',
            'starts_at' => '2030-01-10T00:00', 'expires_at' => '2030-02-10T00:00', 'grace_until' => '2030-02-12T00:00']))
            ->assertSessionHasNoErrors();
        $this->assertSame('2030-01-10T00:00:00+00:00', $first->fresh()->expires_at->utc()->toIso8601String());
        $this->assertNull($first->fresh()->grace_until);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic_subscription.transitioned', 'clinic_id' => 50]);
        DB::table('subscription_plans')->where('id', $this->nextPlan)->update(['status' => 'retired']);
        $this->travelTo(now()->setDate(2030, 1, 10));
        $this->get(self::URL.'?q=next&status=active')->assertInertia(fn (Assert $page) => $page
            ->has('terms.data', 1)->where('coverage.plan.code', 'NEXT')->where('coverage.state', 'current'));
        $this->travelTo(now()->setDate(2030, 2, 10));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('coverage.state', 'grace'));
        $this->travelTo(now()->setDate(2030, 2, 12));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('coverage.state', 'expired'));
    }

    public function test_cancellation_renewal_and_clinic_scope(): void
    {
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($clinicUser)->get(self::URL)->assertForbidden();
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->actingAs($this->owner)->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $first = ClinicSubscription::query()->sole();
        $this->patch(self::URL.'/'.$first->id.'/renewal', ['auto_renew' => true])->assertSessionHasNoErrors();
        $this->assertTrue($first->fresh()->auto_renew);
        $other = str_replace('clinics/50', 'clinics/51', self::URL);
        $this->patch($other.'/'.$first->id.'/cancel', ['reason' => 'Mistake'])->assertNotFound();
        $this->patch(self::URL.'/'.$first->id.'/cancel')->assertSessionHasErrors('reason');
        $this->patch(self::URL.'/'.$first->id.'/cancel', ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $first->fresh()->status->value);
        $this->assertFalse($first->fresh()->auto_renew);
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic_subscription.renewal_changed', 'clinic_id' => 50]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic_subscription.cancelled', 'clinic_id' => 50]);
    }

    public function test_database_rejects_overlaps_invalid_windows_and_inactive_plans(): void
    {
        $table = DB::table('clinic_subscriptions');
        $row = ['clinic_id' => 50, 'plan_id' => $this->plan, 'starts_at' => '2030-01-02 00:00:00', 'expires_at' => '2030-02-01 00:00:00'];
        $id = $table->insertGetId($row);
        $draft = DB::table('subscription_plans')->insertGetId(['code' => 'DRAFT', 'name' => 'Draft']);
        foreach ([
            fn () => $table->insert($row),
            fn () => $table->insert([...$row, 'clinic_id' => 51, 'plan_id' => $draft]),
            fn () => $table->insert([...$row, 'clinic_id' => 51, 'grace_until' => $row['starts_at']]),
            fn () => (clone $table)->where('id', $id)->update(['clinic_id' => 51]),
            fn () => (clone $table)->where('id', $id)->delete(),
        ] as $operation) {
            try {
                DB::transaction($operation);
                $this->fail('The database accepted an invalid subscription.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_subscriptions', 1);
            }
        }
    }
}
