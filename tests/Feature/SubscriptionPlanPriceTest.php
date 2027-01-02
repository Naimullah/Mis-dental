<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlanPrice;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The database guards compare with the real UTC date, so these tests use far past and far future dates. */
class SubscriptionPlanPriceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $plan;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'XX', 'iso3' => 'XXX', 'english_name' => 'Retired land', 'is_active' => false],
        ]);
        DB::table('currencies')->insert([
            ['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => true],
        ]);
        $this->plan = DB::table('subscription_plans')->insertGetId(['code' => 'BASIC', 'name' => 'Basic']);
        $this->url = "/platform/subscription-plans/{$this->plan}/prices";
    }

    public function test_add_correct_remove_and_audit_an_upcoming_price(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->payload(['amount' => '99999999999.99']))->assertSessionHasNoErrors();
        $id = SubscriptionPlanPrice::query()->sole()->id;
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->where('prices.data.0.amount', '99999999999.99')->where('prices.data.0.phase', 'upcoming'));

        $this->put("{$this->url}/{$id}", $this->payload(['amount' => '12.5']))->assertSessionHasNoErrors();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('prices.data.0.amount', '12.50'));
        $this->delete("{$this->url}/{$id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('subscription_plan_prices', ['deleted_at' => null]);
        foreach (['created', 'updated', 'removed'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'subscription_plan_price.'.$event]);
        }
    }

    public function test_validation_and_overlap(): void
    {
        $this->actingAs($this->owner);
        foreach ([
            'amount' => ['amount' => '1.234'],
            'country_code' => ['country_code' => 'XX'],
            'currency_code' => ['currency_code' => 'ZZZ'],
            'billing_period_months' => ['billing_period_months' => 2],
            'effective_from' => ['effective_from' => '2000-01-01'],
            'effective_to' => ['effective_to' => '2090-01-01'],
            'plan_id' => ['plan_id' => 99],
        ] as $field => $override) {
            $this->post($this->url, $this->payload($override))->assertSessionHasErrors($field);
        }
        $this->post($this->url, $this->payload(['amount' => '-1']))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('subscription_plan_prices', 0);

        $this->post($this->url, $this->payload(['effective_to' => '2091-01-01']))->assertSessionHasNoErrors();
        $this->post($this->url, $this->payload(['effective_from' => '2090-06-01']))->assertSessionHasErrors('effective_from');
        // The end date is excluded, and another billing period does not collide.
        $this->post($this->url, $this->payload(['effective_from' => '2091-01-01']))->assertSessionHasNoErrors();
        $this->post($this->url, $this->payload(['billing_period_months' => 12]))->assertSessionHasNoErrors();
    }

    public function test_a_started_price_only_ends_once_and_a_retired_plan_only_ends_prices(): void
    {
        $id = $this->row(['effective_from' => '2000-01-01']);
        $this->actingAs($this->owner);
        $this->put("{$this->url}/{$id}", $this->payload())->assertSessionHasErrors('amount');
        $this->delete("{$this->url}/{$id}")->assertSessionHasErrors('amount');
        $this->patch("{$this->url}/{$id}/end", ['effective_to' => '2001-01-01'])->assertSessionHasErrors('effective_to');

        DB::table('subscription_plans')->update(['status' => 'retired']);
        $this->post($this->url, $this->payload(['billing_period_months' => 12]))->assertSessionHasErrors('amount');
        $this->patch("{$this->url}/{$id}/end", ['effective_to' => '2090-01-01'])->assertSessionHasNoErrors();
        $this->patch("{$this->url}/{$id}/end", ['effective_to' => '2091-01-01'])->assertSessionHasErrors('effective_to');
        $this->assertDatabaseHas('subscription_plan_prices', ['id' => $id, 'effective_to' => '2090-01-01']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'subscription_plan_price.ended']);
    }

    public function test_permissions_plan_scope_and_listing(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $id = $this->row(['effective_from' => '2000-01-01', 'effective_to' => '2001-01-01']);
        $this->row(['effective_from' => '2090-01-01']);
        $other = DB::table('subscription_plans')->insertGetId(['code' => 'PRO', 'name' => 'Pro']);

        $this->actingAs($this->owner)->patch("/platform/subscription-plans/{$other}/prices/{$id}/end", ['effective_to' => '2090-01-01'])->assertNotFound();
        $this->get("/platform/subscription-plans/{$other}/prices")->assertInertia(fn (Assert $page) => $page->has('prices.data', 0));
        $this->get($this->url.'?phase=ended&country=AF&currency=AFN&period=1')->assertInertia(fn (Assert $page) => $page->has('prices.data', 1));
        $this->get($this->url.'?sort=effective_from&direction=asc')->assertInertia(fn (Assert $page) => $page->where('prices.data.0.id', $id));
        $this->getJson($this->url.'?sort=plan_id')->assertUnprocessable();

        $this->actingAs(User::factory()->create())->get($this->url)->assertForbidden();
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'price_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_SUBSCRIPTION_PLAN_PRICES)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($viewer)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post($this->url, $this->payload())->assertForbidden();
        $this->delete("{$this->url}/{$id}")->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get($this->url)->assertForbidden();
    }

    public function test_restore_is_authorized_unstarted_and_overlap_safe(): void
    {
        $id = $this->row(['effective_from' => '2092-01-01']);
        $this->actingAs($this->owner);

        $this->delete("{$this->url}/{$id}")->assertSessionHasNoErrors();
        $this->get($this->url.'?phase=removed')->assertInertia(fn (Assert $page) => $page
            ->has('prices.data', 1)->where('prices.data.0.phase', 'removed'));
        $this->patch("{$this->url}/{$id}/restore", [])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('subscription_plan_prices', ['id' => $id, 'deleted_at' => null]);

        $this->delete("{$this->url}/{$id}")->assertSessionHasNoErrors();
        $this->row(['effective_from' => '2093-01-01']);
        $this->patch("{$this->url}/{$id}/restore", [])
            ->assertSessionHasErrors('effective_from');

        $plain = User::factory()->create();
        $this->actingAs($plain)->patch("{$this->url}/{$id}/restore", [])
            ->assertForbidden();
    }

    public function test_database_protects_history_and_periods(): void
    {
        $id = $this->row(['effective_from' => '2000-01-01']);
        $update = fn (array $values) => fn () => DB::table('subscription_plan_prices')->where('id', $id)->update($values);
        $invalid = [
            'overlap' => fn () => $this->row(['effective_from' => '2090-01-01']),
            'bad period' => fn () => $this->row(['billing_period_months' => 5]),
            'negative' => fn () => $this->row(['billing_period_months' => 3, 'amount' => -1]),
            'reversed' => fn () => $this->row(['billing_period_months' => 3, 'effective_to' => '1999-01-01']),
            'repriced' => $update(['amount' => 1]),
            'ended in the past' => $update(['effective_to' => '2001-01-01']),
            'deleted' => fn () => DB::table('subscription_plan_prices')->delete(),
            'plan deleted' => fn () => DB::table('subscription_plans')->delete(),
        ];
        foreach ($invalid as $case => $write) {
            try {
                DB::transaction($write);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->assertDatabaseCount('subscription_plan_prices', 1);
            }
        }

        $update(['effective_to' => '2090-01-01'])();
        $this->expectException(QueryException::class);
        $update(['effective_to' => '2091-01-01'])();
    }

    /** @param array<string, mixed> $override */
    private function row(array $override = []): int
    {
        return DB::table('subscription_plan_prices')->insertGetId([...[
            'plan_id' => $this->plan, 'country_code' => 'AF', 'currency_code' => 'AFN', 'billing_period_months' => 1,
            'amount' => 100, 'effective_from' => '2090-01-01',
        ], ...$override]);
    }

    /** @param array<string, mixed> $override */
    private function payload(array $override = []): array
    {
        return [...[
            'country_code' => 'AF', 'currency_code' => 'AFN', 'billing_period_months' => 1,
            'amount' => '100', 'effective_from' => '2090-01-01', 'effective_to' => null,
        ], ...$override];
    }
}
