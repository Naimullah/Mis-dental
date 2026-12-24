<?php

namespace Tests\Feature;

use App\Enums\PatientPaymentStatus;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentMethod;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Database rules of `patient_payments` and `account_balances` (table 086). The service rules are in PatientPaymentAccessTest. */
class PatientPaymentSchemaTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const NOW = '2026-12-20 04:00:00';

    private const PATH = 'database/migrations/finance/2026_12_21_150000_create_patient_payments_table.php';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['AFN' => 2, 'USD' => 2, 'JPY' => 0] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    /** @return array<string, mixed> A clinic with a branch, patient, cash account and payment method. */
    private function office(int $clinic): array
    {
        $f = $this->fixture($clinic, true);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic, 'registration_status' => 'registered',
            'registration_number' => 'R-'.$clinic, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['legal_entity_id' => $entity]);
        $f['account'] = FinancialAccount::factory()->create(['clinic_id' => $clinic, 'branch_id' => $f['branch'], 'legal_entity_id' => $entity, 'created_by' => $f['user']])->id;
        $f['method'] = PaymentMethod::factory()->create()->code;

        return $f;
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $override = []): array
    {
        static $n = 0;
        $n++;

        return $override + ['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'], 'collected_at_branch_id' => $f['branch'], 'receipt_no' => "R-$n",
            'financial_account_id' => $f['account'], 'amount' => 10.5, 'currency_code' => 'AFN', 'payment_method' => $f['method'], 'paid_at' => self::NOW,
            'status' => 'pending', 'idempotency_key' => "key-$n"];
    }

    private function payments(): Builder
    {
        return DB::table('patient_payments');
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the database to refuse the write.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }

    public function test_replay_columns_indexes_model_factory_and_populated_rollback_refusal(): void
    {
        $f = $this->office(61);
        $migration = require base_path(self::PATH);
        $migration->down();
        $this->assertSame([false, false], [Schema::hasTable('patient_payments'), Schema::hasTable('account_balances')]);
        $migration->up();

        $this->assertSame(['id', 'clinic_id', 'patient_id', 'collected_at_branch_id', 'receipt_no', 'financial_account_id', 'amount', 'currency_code',
            'payment_method', 'external_reference', 'paid_at', 'status', 'received_by', 'reversed_at', 'reversal_reason', 'idempotency_key'], Schema::getColumnListing('patient_payments'));
        $this->assertSame(['clinic_id', 'financial_account_id', 'balance', 'updated_at'], Schema::getColumnListing('account_balances'));
        $indexes = collect(Schema::getIndexes('patient_payments'))->pluck('name')->all();
        foreach (['payments_patient_id', 'payments_collected_at_branch_id', 'payments_financial_account_id', 'payments_currency_code', 'payments_received_by', 'payments_payment_method', 'payments_listing'] as $index) {
            $this->assertContains($index, $indexes);
        }

        $payment = PatientPayment::factory()->state(['clinic_id' => 61, 'patient_id' => $f['patient'], 'collected_at_branch_id' => $f['branch'],
            'financial_account_id' => $f['account'], 'payment_method' => $f['method']])->create();
        $payment = PatientPayment::query()->whereKey($payment->getKey())->firstOrFail();
        $this->assertSame(PatientPaymentStatus::Pending, $payment->getAttribute('status'));
        $this->assertArrayNotHasKey('reversal_reason', $payment->toArray());
        $this->assertArrayNotHasKey('idempotency_key', $payment->toArray());

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_money_text_status_and_account_rules(): void
    {
        $f = $this->office(61);
        $this->payments()->insert($this->row($f));
        $this->payments()->insert($this->row($f, ['amount' => 0.0001, 'external_reference' => str_repeat('x', 40), 'receipt_no' => str_repeat('r', 40), 'idempotency_key' => str_repeat('k', 80)]));

        foreach ([
            ['amount' => 0], ['amount' => -1], ['amount' => 1.00001], ['amount' => 1000000000000000], ['amount' => 'ten'],
            ['receipt_no' => ' '], ['receipt_no' => str_repeat('r', 41)], ['idempotency_key' => ' '], ['idempotency_key' => str_repeat('k', 81)],
            ['external_reference' => str_repeat('x', 41)], ['status' => 'refunded'], ['status' => 'posted'], ['paid_at' => 'not a time'],
            ['currency_code' => 'USD'], ['currency_code' => 'XXX'], ['payment_method' => 'NO_SUCH_METHOD'], ['received_by' => 999999],
            ['collected_at_branch_id' => 999999], ['patient_id' => 999999], ['financial_account_id' => 999999], ['clinic_id' => 999999],
        ] as $bad) {
            $this->reject(fn () => $this->payments()->insert($this->row($f, $bad)));
        }
        $this->assertSame(2, $this->payments()->count());
    }

    public function test_payments_cannot_cross_clinics_and_receipt_and_key_are_unique_per_clinic(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $this->payments()->insert($this->row($f, ['receipt_no' => 'RCT-1', 'idempotency_key' => 'K-1']));

        $this->reject(fn () => $this->payments()->insert($this->row($f, ['receipt_no' => 'RCT-1'])));
        $this->reject(fn () => $this->payments()->insert($this->row($f, ['idempotency_key' => 'K-1'])));
        $this->payments()->insert($this->row($other, ['receipt_no' => 'RCT-1', 'idempotency_key' => 'K-1']));

        $this->reject(fn () => $this->payments()->insert($this->row($f, ['patient_id' => $other['patient']])));
        $this->reject(fn () => $this->payments()->insert($this->row($f, ['collected_at_branch_id' => $other['branch']])));
        $this->reject(fn () => $this->payments()->insert($this->row($f, ['financial_account_id' => $other['account']])));
        $this->assertSame(2, $this->payments()->count());

        // The account's currency must match, and an account of the whole clinic (no branch) takes a payment from any branch.
        $yen = FinancialAccount::factory()->create(['clinic_id' => 61, 'branch_id' => null, 'legal_entity_id' => DB::table('clinic_branches')->where('id', $f['branch'])->value('legal_entity_id'),
            'created_by' => $f['user'], 'currency_code' => 'JPY']);
        $this->reject(fn () => $this->payments()->insert($this->row($f, ['financial_account_id' => $yen->id])));
        $this->payments()->insert($this->row($f, ['financial_account_id' => $yen->id, 'currency_code' => 'JPY', 'amount' => 100]));
        $this->assertSame(3, $this->payments()->count());
    }

    public function test_the_state_path_and_protected_fields(): void
    {
        $f = $this->office(61);
        $id = $this->payments()->insertGetId($this->row($f, ['amount' => 20]));
        $payment = fn () => $this->payments()->where('id', $id);

        // Pending: only the amount and the external reference may change.
        $this->assertSame(1, $payment()->update(['amount' => 21, 'external_reference' => 'EXT-1']));
        foreach ([['receipt_no' => 'X'], ['idempotency_key' => 'X'], ['patient_id' => 0], ['currency_code' => 'USD'], ['payment_method' => 'X'], ['paid_at' => '2026-12-21 00:00:00'], ['received_by' => 1]] as $change) {
            $this->reject(fn () => $payment()->update($change));
        }
        $this->reject(fn () => $payment()->update(['status' => 'reversed', 'reversed_at' => self::NOW, 'reversal_reason' => 'skipped posting']));
        $this->reject(fn () => $payment()->update(['reversal_reason' => 'only a reason']));

        $this->assertSame(1, $payment()->update(['status' => 'posted']));
        $this->reject(fn () => $payment()->update(['amount' => 22]));
        $this->reject(fn () => $payment()->update(['external_reference' => 'EXT-2']));
        $this->reject(fn () => $payment()->update(['status' => 'pending']));
        $this->reject(fn () => $payment()->update(['status' => 'reversed']));
        $this->reject(fn () => $payment()->update(['status' => 'reversed', 'reversed_at' => self::NOW, 'reversal_reason' => '   ']));
        $this->reject(fn () => $payment()->update(['status' => 'reversed', 'reversed_at' => 'never', 'reversal_reason' => 'x']));
        $this->assertSame(1, $payment()->update(['status' => 'reversed', 'reversed_at' => self::NOW, 'reversal_reason' => 'Entered twice (fictional)']));

        // Reversed is final.
        $this->reject(fn () => $payment()->update(['status' => 'posted', 'reversed_at' => null, 'reversal_reason' => null]));
        $this->reject(fn () => $payment()->update(['reversal_reason' => 'changed']));
        $this->assertSame('reversed', $payment()->value('status'));
    }

    public function test_payments_are_never_deleted_and_parents_cannot_be_removed(): void
    {
        $f = $this->office(61);
        $pending = $this->payments()->insertGetId($this->row($f));
        $posted = $this->payments()->insertGetId($this->row($f));
        $this->payments()->where('id', $posted)->update(['status' => 'posted']);

        $this->reject(fn () => $this->payments()->where('id', $pending)->delete());
        $this->reject(fn () => $this->payments()->where('id', $posted)->delete());
        $this->reject(fn () => DB::table('financial_accounts')->where('id', $f['account'])->delete());
        $this->reject(fn () => DB::table('patients')->where('id', $f['patient'])->delete());
        $this->reject(fn () => DB::table('payment_methods')->where('code', $f['method'])->delete());
        $this->assertSame(2, $this->payments()->count());
    }

    public function test_account_balances_are_one_exact_row_per_account_of_the_clinic(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $balance = fn (array $row) => DB::table('account_balances')->insert($row + ['clinic_id' => 61, 'financial_account_id' => $f['account'], 'balance' => 12.3456, 'updated_at' => self::NOW]);

        $balance([]);
        $this->assertEquals(12.3456, DB::table('account_balances')->value('balance'));
        $this->reject(fn () => $balance([]));
        $this->reject(fn () => $balance(['financial_account_id' => $other['account']]));
        $this->reject(fn () => $balance(['financial_account_id' => 999999]));
        $this->reject(fn () => $balance(['clinic_id' => 999999]));
        $this->reject(fn () => $balance(['clinic_id' => 62]));
        $this->assertSame(1, DB::table('account_balances')->count());

        DB::table('account_balances')->insert(['clinic_id' => 62, 'financial_account_id' => $other['account'], 'balance' => -5, 'updated_at' => self::NOW]);
        foreach ([1.00001, 1000000000000000, 'ten'] as $bad) {
            $this->reject(fn () => DB::table('account_balances')->where('clinic_id', 62)->update(['balance' => $bad]));
        }
        $this->assertEquals(-5, DB::table('account_balances')->where('clinic_id', 62)->value('balance'));
    }

    public function test_the_demo_seeder_is_registered_in_the_demo_list(): void
    {
        $this->assertStringContainsString('DemoPatientPaymentSeeder::class,', (string) file_get_contents(base_path('database/seeders/DemoDataSeeder.php')));
        $this->assertStringContainsString('PaymentMethodSeeder::class,', (string) file_get_contents(base_path('database/seeders/DemoDataSeeder.php')));
    }
}
