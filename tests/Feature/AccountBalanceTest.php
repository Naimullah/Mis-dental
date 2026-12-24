<?php

namespace Tests\Feature;

use App\Enums\PatientPaymentStatus;
use App\Models\Audit\AuditLog;
use App\Models\Finance\AccountBalance;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentMethod;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\AccountBalanceService;
use Database\Seeders\Finance\DemoAccountBalanceSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class AccountBalanceTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private FinancialAccount $account;

    private AccountBalanceService $balances;

    /** @var array<string, mixed> */
    private array $payment;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('currencies')->updateOrInsert(['code' => 'AFN'], ['english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        $f = $this->fixture(88, true);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 88, 'country_code' => 'AF', 'legal_name' => 'Operator 88', 'registration_status' => 'registered',
            'registration_number' => 'R-88', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['legal_entity_id' => $entity]);
        $this->account = FinancialAccount::factory()->create(['clinic_id' => 88, 'legal_entity_id' => $entity, 'created_by' => $f['user']]);
        $this->payment = ['clinic_id' => 88, 'financial_account_id' => $this->account->id,
            'patient_id' => $f['patient'], 'collected_at_branch_id' => $f['branch'], 'payment_method' => PaymentMethod::factory()->create()->code];
        $this->balances = app(AccountBalanceService::class);
    }

    private function rebuild(): string
    {
        return $this->balances->rebuild(88, $this->account->id);
    }

    // Simulate source history predating the snapshot, without invoking the live writer.
    private function posted(string $amount): PatientPayment
    {
        $payment = PatientPayment::factory()->create(['amount' => $amount] + $this->payment);
        $payment->status = PatientPaymentStatus::Posted;
        $payment->saveOrFail();

        return $payment;
    }

    public function test_migration_retains_rows_and_adds_direct_and_composite_references(): void
    {
        $migration = require database_path('migrations/finance/2026_12_22_180000_protect_account_balances_table.php');
        $migration->down();
        $row = AccountBalance::factory()->forAccount($this->account)->make(['balance' => '-12.3456']);
        DB::table('account_balances')->insert($row->getAttributes());
        $before = DB::table('account_balances')->first();
        $migration->up();
        $this->assertEquals($before, DB::table('account_balances')->first());
        $columns = collect(DB::select('PRAGMA table_info(account_balances)'));
        $this->assertSame(['BIGINT', 'BIGINT', 'NUMERIC(19,4)', 'TIMESTAMPTZ'], $columns->pluck('type')->all());
        $this->assertSame([1, 1, 1, 1], $columns->pluck('notnull')->all());
        $this->assertSame([1, 2, 0, 0], $columns->pluck('pk')->all());
        $refs = collect(DB::select('PRAGMA foreign_key_list(account_balances)'));
        $this->assertEqualsCanonicalizing(['clinics', 'financial_accounts', 'financial_accounts'], $refs->pluck('table')->all());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(account_balances)'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove protections');
        $migration->down();
    }

    public function test_read_only_model_and_database_guards(): void
    {
        $this->assertSame('0.0000', $this->rebuild());
        $row = AccountBalance::query()->sole();
        $this->assertSame('0.0000', $row->balance);
        $blocked = [];
        foreach (['save' => [], 'delete' => [], 'increment' => ['balance'], 'decrementEach' => [['balance' => 1]]] as $method => $args) {
            try {
                $row->$method(...$args);
            } catch (LogicException $e) {
                $blocked[] = $method;
                $this->assertStringContainsString('Account balances', $e->getMessage());
            }
        }
        $this->assertSame(['save', 'delete', 'increment', 'decrementEach'], $blocked);
        foreach ([
            'DELETE FROM account_balances',
            'UPDATE account_balances SET financial_account_id = 999',
            'UPDATE account_balances SET clinic_id = 999',
            'UPDATE account_balances SET balance = 1.23456',
            "UPDATE account_balances SET updated_at = 'invalid'",
            'INSERT OR REPLACE INTO account_balances SELECT * FROM account_balances',
        ] as $sql) {
            try {
                DB::statement($sql);
                $this->fail('Invalid SQL accepted');
            } catch (QueryException $e) {
                $this->assertSame('23000', (string) $e->getCode());
            }
        }
        $this->assertSame('0.0000', $this->rebuild());
    }

    public function test_rebuild_uses_only_posted_amounts_for_this_account_and_audits_once(): void
    {
        $this->posted('0.1001');
        $this->posted('0.2002');
        $reversed = $this->posted('100');
        $reversed->forceFill(['status' => 'reversed', 'reversed_at' => now(), 'reversal_reason' => 'correction'])->saveOrFail();
        PatientPayment::factory()->create($this->payment);
        $other = FinancialAccount::factory()->create(['clinic_id' => 88, 'legal_entity_id' => $this->account->legal_entity_id, 'created_by' => $this->account->created_by]);
        $this->payment['financial_account_id'] = $other->id;
        $this->posted('99');

        $this->assertSame('0.3003', $this->rebuild());
        $before = AccountBalance::query()->sole();
        $this->assertSame('0.3003', $before->balance);
        $this->travel(2)->hours();
        $this->assertSame('0.3003', $this->rebuild());
        $this->assertSame($before->getAttributes(), AccountBalance::query()->sole()->getAttributes());
        $event = AuditLog::where('action', 'account_balance.rebuilt')->sole();
        $this->assertTrue(app(AuditTrail::class)->verify($event));
        $this->assertDatabaseCount('patient_payments', 5);
    }

    public function test_replaying_each_transition_and_rebuilding_agree(): void
    {
        $p = PatientPayment::factory()->create(['amount' => '0.20'] + $this->payment);
        $p->status = PatientPaymentStatus::Posted;
        $this->balances->saveTransition($p);
        $this->balances->saveTransition($p);
        $this->assertSame('0.2000', $this->rebuild());
        $stale = clone $p;
        $p->forceFill(['status' => 'reversed', 'reversed_at' => now(), 'reversal_reason' => 'correct receipt']);
        $this->balances->saveTransition($p);
        $this->balances->saveTransition($p);
        try {
            $this->balances->saveTransition($stale);
            $this->fail('Stale post after reversal was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }
        $this->assertSame('0.0000', $this->rebuild());
        $this->assertDatabaseCount('account_balances', 1);
    }

    public function test_opening_amount_is_flagged_and_never_overwritten(): void
    {
        $this->posted('10');
        $this->rebuild();
        DB::table('account_balances')->update(['balance' => '13.71']);
        $before = AccountBalance::query()->sole()->getAttributes();
        try {
            $this->rebuild();
            $this->fail('Diverging balance accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('opening balance', $e->getMessage());
        }
        $this->assertSame($before, AccountBalance::query()->sole()->getAttributes());
    }

    public function test_wrong_clinic_cannot_rebuild(): void
    {
        $this->expectException(RecordNotFoundException::class);
        $this->balances->rebuild(89, $this->account->id);
    }

    public function test_unrepresentable_total_cannot_be_written(): void
    {
        $this->posted('999999999999999');
        $this->posted('0.01');
        try {
            $this->rebuild();
            $this->fail('Lossy amount accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $this->assertDatabaseCount('account_balances', 0);
    }

    public function test_failed_rebuild_audit_rolls_back(): void
    {
        $this->posted('50');
        DB::unprepared("CREATE TRIGGER stop_balance_audit BEFORE INSERT ON audit_logs WHEN NEW.action='account_balance.rebuilt' BEGIN SELECT RAISE(ABORT,'test'); END");
        try {
            $this->rebuild();
            $this->fail('Audit failure ignored');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode());
        }
        $this->assertDatabaseCount('account_balances', 0);
        $this->assertDatabaseHas('patient_payments', ['status' => 'posted', 'amount' => 50]);
    }

    public function test_demo_seed_only_initializes_demo_accounts_once(): void
    {
        PatientPayment::factory()->create(['idempotency_key' => 'demo-payment-086', 'receipt_no' => 'DEMO-086'] + $this->payment);
        $this->seed(DemoAccountBalanceSeeder::class);
        $this->assertDatabaseCount('account_balances', 0);
        DB::table('clinics')->where('id', 88)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoAccountBalanceSeeder::class);
        $this->seed(DemoAccountBalanceSeeder::class);
        $this->assertSame('0.0000', AccountBalance::query()->sole()->balance);
        $this->assertSame(1, AuditLog::where('action', 'account_balance.rebuilt')->count());
    }

    public function test_no_direct_http_surface(): void
    {
        $matches = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => preg_match(
            '/account[-_\/.]?balances?/i',
            $route->uri().' '.$route->getName().' '.$route->getActionName(),
        ) === 1);
        $this->assertCount(0, $matches);
    }
}
