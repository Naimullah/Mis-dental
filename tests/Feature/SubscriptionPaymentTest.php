<?php

namespace Tests\Feature;

use App\Enums\SubscriptionPaymentStatus as Status;
use App\Models\Subscriptions\ClinicSubscription;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Users\User;
use App\Services\Subscriptions\PaymentVerifier;
use App\Services\Subscriptions\VerifiedPayment;
use Database\Seeders\Subscriptions\DemoSubscriptionPaymentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class SubscriptionPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private ClinicSubscription $term;
    private string $url;
    private const DATA = ['payment_reference' => 'TEST:9001', 'amount' => '12.345', 'currency_code' => 'USD',
        'idempotency_key' => 'private-attempt-9001'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        $this->travelTo(now()->setDate(2030, 1, 1)->startOfDay());
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        DB::table('currencies')->insert([
            ['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => true],
            ['code' => 'JPY', 'english_name' => 'Yen', 'minor_units' => 0, 'is_active' => true],
            ['code' => 'KWD', 'english_name' => 'Dinar', 'minor_units' => 3, 'is_active' => true],
            ['code' => 'XXX', 'english_name' => 'Disabled', 'minor_units' => 2, 'is_active' => false],
        ]);
        $plan = DB::table('subscription_plans')->insertGetId(['code' => 'START', 'name' => 'Start']);
        DB::table('subscription_plans')->update(['status' => 'active']);
        $base = '/platform/tenants/clinics/50/subscriptions';
        $this->actingAs($this->owner)->post($base, ['plan_id' => $plan,
            'starts_at' => '2030-01-02T00:00', 'expires_at' => '2030-02-01T00:00'])->assertSessionHasNoErrors();
        $this->term = ClinicSubscription::sole();
        $this->url = $base.'/'.$this->term->id.'/payments';
        $this->from($this->url);
    }

    private function register(): string
    {
        $this->post($this->url, self::DATA)->assertSessionHasNoErrors()->assertRedirect($this->url);

        return $this->url.'/'.SubscriptionPayment::sole()->id;
    }

    private function evidence(Status $status, string $event, array $overrides = []): void
    {
        $verified = new VerifiedPayment(...($overrides + [
            'providerEventId' => $event, 'subscriptionId' => $this->term->id, 'reference' => self::DATA['payment_reference'],
            'amount' => '12.35', 'currency' => 'USD', 'status' => $status, 'occurredAt' => now()->subMinute(),
        ]));
        $this->app->instance(PaymentVerifier::class, new class($verified) implements PaymentVerifier {
            public function __construct(private VerifiedPayment $event) {}
            public function verify(SubscriptionPayment $payment, Status $target): VerifiedPayment
            {
                return $this->event;
            }
        });
    }

    public function test_registration_replay_and_verified_transitions_are_audited_once(): void
    {
        $before = $this->term->getAttributes();
        $events = DB::table('subscription_events')->count();
        $url = $this->register();
        $this->assertSame($url, $this->register());
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->assertSame('12.3500', SubscriptionPayment::sole()->amount);
        $this->assertNull(SubscriptionPayment::sole()->paid_at);
        $this->evidence(Status::Confirmed, 'event-a');
        $this->patch($url.'/confirm')->assertSessionHasNoErrors();
        $this->patch($url.'/confirm')->assertSessionHasNoErrors();
        $paid = SubscriptionPayment::sole()->paid_at;
        $this->assertTrue($paid->equalTo(now()->subMinute()));
        $this->evidence(Status::Failed, 'event-b');
        $this->patchJson($url.'/fail')->assertUnprocessable();
        $this->evidence(Status::Reversed, 'event-a');
        $this->patchJson($url.'/reverse')->assertUnprocessable();
        $this->evidence(Status::Reversed, 'event-c');
        $this->patch($url.'/reverse')->assertSessionHasNoErrors();
        $this->patch($url.'/reverse')->assertSessionHasNoErrors();
        $this->assertSame(Status::Reversed, SubscriptionPayment::sole()->status);
        $this->assertTrue($paid->equalTo(SubscriptionPayment::sole()->paid_at));
        $this->evidence(Status::Confirmed, 'different');
        $this->patchJson($url.'/confirm')->assertUnprocessable();
        $this->assertSame($url, $this->register());
        $this->assertSame($before, $this->term->fresh()->getAttributes());
        $this->assertDatabaseCount('subscription_events', $events);
        $logs = DB::table('audit_logs')->where('entity_type', 'subscription_payment')->get();
        $this->assertCount(3, $logs);
        foreach (['registered', 'confirmed', 'reversed'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['clinic_id' => 50, 'actor_id' => $this->owner->id,
                'entity_id' => (string) SubscriptionPayment::sole()->id, 'action' => 'subscription_payment.'.$action]);
        }
        $this->assertStringNotContainsString(self::DATA['idempotency_key'], $logs->toJson());
        $this->assertStringNotContainsString('event-a', DB::table('audit_log_changes')->get()->toJson());
    }

    public function test_evidence_is_mandatory_and_failure_is_terminal(): void
    {
        $url = $this->register();
        $this->patchJson($url.'/confirm')->assertUnprocessable();
        $this->patchJson($url.'/confirm', ['paid' => true])->assertUnprocessable();
        $this->patchJson($url.'/confirm', ['status' => 'confirmed'])->assertUnprocessable();
        $this->evidence(Status::Reversed, 'early');
        $this->patchJson($url.'/reverse')->assertUnprocessable();
        foreach ([['amount' => '12.349'], ['currency' => 'JPY'], ['subscriptionId' => 1000],
            ['reference' => 'OTHER'], ['occurredAt' => now()->addDay()], ['providerEventId' => '']] as $bad) {
            $this->evidence(Status::Confirmed, 'invalid', $bad);
            $this->patchJson($url.'/confirm')->assertUnprocessable();
        }
        $this->evidence(Status::Failed, 'declined');
        $this->patch($url.'/fail')->assertSessionHasNoErrors();
        $this->assertSame(Status::Failed, SubscriptionPayment::sole()->status);
        $this->assertNull(SubscriptionPayment::sole()->paid_at);
        $this->evidence(Status::Confirmed, 'late');
        $this->patchJson($url.'/confirm')->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['action' => 'subscription_payment.failed']);
    }

    public function test_permissions_term_scope_and_listing(): void
    {
        $url = $this->register();
        $this->get($this->url.'?q=9001&sort=reference&status=pending')->assertOk()->assertInertia(fn (Page $p) => $p
            ->component('platform/tenants/clinics/subscriptions/payments')->has('payments.data', 1)
            ->where('payments.data.0.amount', '12.3500')->missing('payments.data.0.idempotency_key')
            ->where('verificationAvailable', false));
        $this->get($this->url.'?status=reversed')->assertInertia(fn (Page $p) => $p->has('payments.data', 0));
        $foreign = str_replace('clinics/50', 'clinics/51', $this->url);
        $this->get($foreign)->assertNotFound();
        $this->postJson($foreign, self::DATA)->assertNotFound();
        $this->patchJson(str_replace('clinics/50', 'clinics/51', $url).'/confirm')->assertNotFound();
        foreach (['platform', 'clinic'] as $scope) {
            $this->actingAs(User::factory()->create(['scope' => $scope]))->get($this->url)->assertForbidden();
            $this->postJson($this->url, self::DATA)->assertForbidden();
            $this->patchJson($url.'/confirm')->assertForbidden();
        }
    }

    public function test_currency_rounding_precision_and_duplicate_protection(): void
    {
        $this->register();
        foreach ([['amount' => '14'], ['payment_reference' => 'TEST:9002'], ['idempotency_key' => 'different'],
            ['status' => 'confirmed'], ['paid_at' => now()], ['amount' => 1.5]] as $bad) {
            $this->postJson($this->url, $bad + self::DATA)->assertUnprocessable();
        }
        foreach ([['JPY', '9.5', '10.0000'], ['KWD', '1.2345', '1.2350'], ['USD', '1.004', '1.0000']] as $index => [$code, $input, $expected]) {
            $this->post($this->url, ['currency_code' => $code, 'amount' => $input,
                'payment_reference' => 'PAY-'.$index, 'idempotency_key' => 'KEY-'.$index])->assertSessionHasNoErrors();
            $this->assertSame($expected, SubscriptionPayment::where('payment_reference', 'PAY-'.$index)->sole()->amount);
        }
        foreach (['0', '-1', '0.004', '1e5', '999999999999999.9999', '999999999999999.99'] as $amount) {
            $this->postJson($this->url, ['amount' => $amount, 'payment_reference' => 'TRY', 'idempotency_key' => 'try-key'] + self::DATA)
                ->assertUnprocessable();
        }
        $this->postJson($this->url, ['currency_code' => 'XXX', 'payment_reference' => 'OFF', 'idempotency_key' => 'off'] + self::DATA)
            ->assertUnprocessable();
        $this->assertDatabaseCount('subscription_payments', 4);
    }

    public function test_immutable_database_and_demo_seed_replay(): void
    {
        $this->seed(DemoSubscriptionPaymentSeeder::class);
        $this->seed(DemoSubscriptionPaymentSeeder::class);
        $this->assertDatabaseCount('subscription_payments', 1);
        $row = SubscriptionPayment::factory()->for($this->term, 'subscription')->create();
        foreach ([['amount' => 12], ['status' => 'reversed'], ['status' => 'confirmed'], ['paid_at' => now()],
            ['payment_reference' => 'changed'], ['currency_code' => 'JPY']] as $change) {
            try {
                DB::table('subscription_payments')->where('id', $row->id)->update($change);
                $this->fail('Invalid SQL change accepted.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(QueryException::class);
        $row->delete();
    }

    public function test_interleaved_confirmation_audits_the_verified_event_once(): void
    {
        $url = $this->register();
        $this->evidence(Status::Confirmed, 'overlap');
        $payment = SubscriptionPayment::sole();
        $event = app(PaymentVerifier::class)->verify($payment, Status::Confirmed);
        $resolve = function () use ($payment): void {
            app(\App\Services\SubscriptionPayments::class)->confirm(
                $this->owner, \App\Models\Clinics\Clinic::findOrFail(50), $this->term->id, $payment->id
            );
        };
        $this->app->instance(PaymentVerifier::class, new class($event, $resolve) implements PaymentVerifier {
            private bool $entered = false;

            public function __construct(private VerifiedPayment $event, private \Closure $resolve) {}

            public function verify(SubscriptionPayment $payment, Status $target): VerifiedPayment
            {
                if (! $this->entered) {
                    $this->entered = true;
                    ($this->resolve)();
                }

                return $this->event;
            }
        });
        $this->patch($url.'/confirm')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Status::Confirmed, $payment->fresh()->status);
        $this->assertSame(2, DB::table('audit_logs')->where('entity_type', 'subscription_payment')->count());
    }

    public function test_viewer_can_page_but_cannot_write(): void
    {
        $url = $this->register();
        SubscriptionPayment::factory()->count(15)->for($this->term, 'subscription')->create();
        app(\App\Services\Permissions\PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'payment_viewer', 'name' => 'Payment viewer',
            'scope' => 'platform', 'is_system' => false]);
        foreach ([\App\Models\Permissions\Permission::VIEW_CLINIC_SUBSCRIPTIONS,
            \App\Models\Permissions\Permission::VIEW_SUBSCRIPTION_PAYMENTS] as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role,
                'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($viewer)->get($this->url.'?page=2')->assertInertia(fn (Page $page) => $page
            ->where('canCreate', false)->where('canUpdate', false)->has('payments.data', 1)->where('payments.total', 16));
        $this->postJson($this->url, self::DATA)->assertForbidden();
        $this->patchJson($url.'/confirm')->assertForbidden();
    }

    public function test_failed_audit_rolls_back_confirmation(): void
    {
        $url = $this->register();
        $this->evidence(Status::Confirmed, 'success');
        DB::statement("CREATE TRIGGER reject_payment_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'no audit'); END");
        $this->withoutExceptionHandling();
        try {
            $this->patch($url.'/confirm');
            $this->fail('Unaudited payment succeeded.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('no audit', $error->getMessage());
        }
        $this->assertSame(Status::Pending, SubscriptionPayment::sole()->status);
        $this->assertNull(SubscriptionPayment::sole()->paid_at);
    }
}
