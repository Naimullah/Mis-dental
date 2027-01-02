<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Database\Seeders\Finance\DemoPatientPaymentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BypassesBranchLifecycle;
use Tests\TestCase;

class PatientPaymentAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;
    use BypassesBranchLifecycle;

    private const ALL = [Permission::VIEW_PATIENT_PAYMENTS, Permission::CREATE_PATIENT_PAYMENTS, Permission::UPDATE_PATIENT_PAYMENTS, Permission::POST_PATIENT_PAYMENTS, Permission::REVERSE_PATIENT_PAYMENTS];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 20:00:00'); // already 21 December in Kabul
        foreach (['AFN' => true, 'USD' => true, 'EUR' => false] as $code => $active) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => 2, 'is_active' => $active]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    /** @return array<string, int> A clinic branch ready to post: entity, locale, time zone, numbering policy. */
    private function office(int $clinic): array
    {
        $f = $this->fixture($clinic, true);
        $f['entity'] = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic, 'registration_status' => 'registered',
            'registration_number' => 'R-'.$clinic, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update([
            'legal_entity_id' => $f['entity'], 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'time_zone' => 'Asia/Kabul',
        ]);
        $policy = DocumentNumberingPolicy::factory()->forClinic($clinic, $f['branch'])->state(['document_type' => 'receipt', 'prefix' => 'RCT'])->create();
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);
        $f['policy'] = $policy->id;

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'inv_'.$user->id, 'name' => 'Billing staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** @param array<string, int> $f */
    private function url(array $f, string $tail = ''): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/patient-payments".$tail;
    }

    /**
     * @param  array<string, int>  $f
     * @return array<string, mixed>
     */
    private function data(array $f): array
    {
        $account = FinancialAccount::factory()->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity'], 'created_by' => $f['user']]);

        return ['financial_account_id' => $account->id, 'payment_method' => PaymentMethod::factory()->create()->code, 'amount' => '12.345', 'patient_id' => $f['patient'], 'idempotency_key' => 'pay-123'];
    }

    public function test_payment_lifecycle(): void
    {
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f));
        $this->withoutVite()->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/patient-payments/index')->has('accounts', 1)->has('methods', 1)->has('patients'));
        $this->postJson($url, $data)->assertStatus(303);
        $this->postJson($url, $data)->assertStatus(303);
        $this->assertDatabaseCount('patient_payments', 1);
        $row = PatientPayment::firstOrFail();
        $this->assertSame('12.3500', $row->amount);
        $path = $url.'/'.$row->id;
        $this->postJson($url, ['amount' => '9'] + $data)->assertUnprocessable();
        $this->patchJson("$path/reverse", ['reversal_reason' => 'secret test'])->assertUnprocessable();
        $this->putJson($path, ['amount' => '15.01'])->assertStatus(303);
        $this->postJson("$path/post")->assertStatus(303);
        $this->assertDatabaseHas('account_balances', ['balance' => 15.01]);
        $this->postJson("$path/post")->assertUnprocessable();
        $this->putJson($path, ['amount' => '11'])->assertUnprocessable();
        $this->patchJson("$path/reverse", ['reversal_reason' => 'secret test'])->assertStatus(303);
        $this->assertDatabaseHas('account_balances', ['balance' => 0]);
        $this->getJson($url)->assertOk()->assertDontSee('secret test');
        $this->assertSame(4, AuditLog::query()->where('action', 'like', 'patient_payment.%')->count());
        $this->expectException(QueryException::class);
        $row->delete();
    }

    public function test_scope(): void
    {
        $a = $this->office(101);
        $b = $this->office(102);
        $data = $this->data($a);
        $other = $this->data($b);
        $url = $this->url($a);
        $this->actingAs($this->staff($a, []))->getJson($url)->assertForbidden();
        $this->actingAs($this->staff($a));
        foreach (['patient_id', 'financial_account_id'] as $field) {
            $this->postJson($url, [$field => $other[$field]] + $data)->assertUnprocessable();
        }
        $this->postJson($url, $data)->assertStatus(303);
        $this->actingAs($this->staff($b))->getJson($this->url($b))->assertJsonPath('total', 0);
        $this->postJson($this->url($b, '/1/post'))->assertNotFound();
        $this->getJson($url)->assertForbidden();
    }

    public function test_duplicate_receipt_rejected_and_failed_audit_rolls_back_post(): void
    {
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, $data)->assertStatus(303);
        $row = PatientPayment::firstOrFail();
        try {
            PatientPayment::factory()->create(['patient_id' => $f['patient'], 'clinic_id' => $f['clinic'], 'collected_at_branch_id' => $f['branch'], 'financial_account_id' => $data['financial_account_id'], 'payment_method' => $data['payment_method'], 'receipt_no' => $row->receipt_no]);
            $this->fail('Duplicate accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('duplicate payment', $e->getMessage());
        }
        DB::unprepared("CREATE TRIGGER stop_payment_audit BEFORE INSERT ON audit_logs WHEN NEW.action='patient_payment.post' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->postJson($url.'/'.$row->id.'/post')->assertServerError();
        $this->assertDatabaseCount('account_balances', 0);
        $this->assertDatabaseHas('patient_payments', ['status' => 'pending']);
    }

    public function test_private_reason_and_filters(): void
    {
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, $data)->assertStatus(303);
        $row = PatientPayment::firstOrFail();
        $path = $url.'/'.$row->id;
        $this->postJson("$path/post")->assertStatus(303);
        $this->patchJson("$path/reverse", ['reversal_reason' => 'hidden-086'])->assertStatus(303);
        $this->getJson($url.'?status=pending')->assertJsonPath('total', 0);
        $this->getJson($url.'?sort=amount&q='.urlencode($row->receipt_no))->assertJsonPath('total', 1)->assertDontSee('hidden-086');
        $this->actingAs($this->staff($f, [Permission::VIEW_PATIENT_PAYMENTS, Permission::VIEW_REVERSAL_REASON_PATIENT_PAYMENTS]))->getJson($url)->assertJsonPath('data.0.reversal_reason', 'hidden-086');
        $this->assertStringNotContainsString('hidden-086', (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]));
        $this->withoutVite()->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/patient-payments/index')->has('payments.data', 1));
    }

    public function test_nonzero_balance_and_multiple_payments(): void
    {
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        DB::table('account_balances')->insert(['clinic_id' => $f['clinic'], 'financial_account_id' => $data['financial_account_id'], 'balance' => '3.71', 'updated_at' => now()]);
        $this->actingAs($this->staff($f));
        foreach (['0.1', '0.2'] as $amount) {
            $this->postJson($url, ['amount' => $amount, 'idempotency_key' => $amount] + $data)->assertStatus(303);
            $path = $url.'/'.PatientPayment::max('id');
            $this->postJson("$path/post")->assertStatus(303);
        }
        $this->assertDatabaseHas('account_balances', ['balance' => 4.01]);
        $this->patchJson("$path/reverse", [])->assertUnprocessable();
        $this->patchJson("$path/reverse", ['reversal_reason' => 'reason'])->assertStatus(303);
        $this->patchJson("$path/reverse", ['reversal_reason' => 'again'])->assertUnprocessable();
        $this->assertDatabaseHas('account_balances', ['balance' => 3.81]);
    }

    public function test_each_action_needs_the_view_permission_and_its_own(): void
    {
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, $data)->assertStatus(303);
        $path = $url.'/'.PatientPayment::firstOrFail()->id;
        $view = Permission::VIEW_PATIENT_PAYMENTS;
        $calls = [
            Permission::CREATE_PATIENT_PAYMENTS => fn () => $this->postJson($url, ['idempotency_key' => 'second'] + $data),
            Permission::UPDATE_PATIENT_PAYMENTS => fn () => $this->putJson($path, ['amount' => '3']),
            Permission::POST_PATIENT_PAYMENTS => fn () => $this->postJson("$path/post"),
            Permission::REVERSE_PATIENT_PAYMENTS => fn () => $this->patchJson("$path/reverse", ['reversal_reason' => 'x']),
        ];

        foreach ($calls as $permission => $call) {
            // The action's grant alone is not enough: the view permission is needed too.
            $this->actingAs($this->staff($f, [$permission]));
            $call()->assertForbidden();
            // The view permission alone opens the list but none of the actions.
            $this->actingAs($this->staff($f, [$view]))->getJson($url)->assertOk();
            $call()->assertForbidden();
            // Another action's grant opens nothing here.
            $other = array_values(array_diff(array_keys($calls), [$permission]))[0];
            $this->actingAs($this->staff($f, [$view, $other]));
            $call()->assertForbidden();
        }
        $this->assertSame(['pending'], PatientPayment::pluck('status')->map->value->all());
        $this->actingAs($this->staff($f, [$view, Permission::UPDATE_PATIENT_PAYMENTS]))->putJson($path, ['amount' => '3'])->assertStatus(303);
        $this->actingAs($this->staff($f, [$view, Permission::POST_PATIENT_PAYMENTS]))->postJson("$path/post")->assertStatus(303);
        $this->actingAs($this->staff($f, [$view, Permission::REVERSE_PATIENT_PAYMENTS]))->patchJson("$path/reverse", ['reversal_reason' => 'x'])->assertStatus(303);
    }

    public function test_invalid_input_is_refused_and_rounding_follows_the_currency(): void
    {
        $this->withoutBranchLifecycleGuard();
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f));
        $post = fn (array $override) => $this->postJson($url, $override + $data + ['x' => 1]);

        foreach ([
            ['amount' => '0'], ['amount' => '-1'], ['amount' => 'abc'], ['amount' => '1e3'], ['amount' => '1,5'], ['amount' => '12.'], ['amount' => '.5'],
            ['amount' => str_repeat('9', 16)], ['amount' => '0.004'], ['amount' => ''], ['external_reference' => str_repeat('x', 41)],
            ['idempotency_key' => ''], ['idempotency_key' => str_repeat('k', 81)], ['patient_id' => 0], ['patient_id' => 'x'],
            ['payment_method' => 'NO_SUCH_METHOD'], ['financial_account_id' => 0], ['status' => 'posted'], ['receipt_no' => 'MINE-1'], ['reversed_at' => '2026-12-21'],
        ] as $bad) {
            $post($bad)->assertUnprocessable();
        }
        $this->postJson($url, $data + ['extra' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('patient_payments', 0);

        // An unusable method, account or legal entity is refused, and a closed branch gives no access at all.
        $method = PaymentMethod::where('code', $data['payment_method'])->firstOrFail();
        DB::table('payment_methods')->where('code', $method->code)->update(['is_active' => false]);
        $this->postJson($url, $data)->assertUnprocessable();
        DB::table('payment_methods')->where('code', $method->code)->update(['is_active' => true]);
        DB::table('financial_accounts')->where('id', $data['financial_account_id'])->update(['is_active' => false]);
        $this->postJson($url, $data)->assertUnprocessable();
        DB::table('financial_accounts')->where('id', $data['financial_account_id'])->update(['is_active' => true]);
        $status = DB::table('clinic_branches')->where('id', $f['branch'])->value('status');
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['status' => 'closed']);
        $this->postJson($url, $data)->assertForbidden();
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['status' => $status]);
        $this->assertDatabaseCount('patient_payments', 0);

        // Half up to the account's currency: 2 decimals for AFN, none for JPY.
        DB::table('currencies')->where('code', 'JPY')->doesntExist() && DB::table('currencies')->insert(['code' => 'JPY', 'english_name' => 'JPY', 'minor_units' => 0, 'is_active' => true]);
        DB::table('currencies')->where('code', 'JPY')->update(['minor_units' => 0, 'is_active' => true]);
        $yen = FinancialAccount::factory()->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity'], 'created_by' => $f['user'], 'currency_code' => 'JPY']);
        $this->postJson($url, ['amount' => '100.5', 'financial_account_id' => $yen->id, 'idempotency_key' => 'yen'] + $data)->assertStatus(303);
        $this->postJson($url, ['amount' => '0.004', 'financial_account_id' => $yen->id, 'idempotency_key' => 'yen-0'] + $data)->assertUnprocessable();
        $this->postJson($url, ['amount' => '2.005', 'idempotency_key' => 'afn'] + $data)->assertStatus(303);
        $rows = [];
        foreach (PatientPayment::orderBy('id')->get() as $payment) {
            $rows[(string) $payment->amount] = $payment->currency_code;
        }
        $this->assertSame(['101.0000' => 'JPY', '2.0100' => 'AFN'], $rows);

        // A retired legal entity takes no new payment (retiring is final, so this comes last).
        DB::table('clinic_legal_entities')->where('id', $f['entity'])->update(['registration_status' => 'retired']);
        $this->postJson($url, ['idempotency_key' => 'late'] + $data)->assertUnprocessable();
    }

    public function test_audit_names_changed_fields_only_and_search_treats_wildcards_as_text(): void
    {
        $f = $this->office(101);
        $data = $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f))->postJson($url, ['external_reference' => 'EXT-A_1'] + $data)->assertStatus(303);
        $row = PatientPayment::firstOrFail();
        $path = $url.'/'.$row->id;
        $this->putJson($path, ['amount' => '33.30', 'external_reference' => 'EXT-A_1'])->assertStatus(303);
        $this->postJson("$path/post")->assertStatus(303);
        $this->patchJson("$path/reverse", ['reversal_reason' => 'Posted to the wrong patient (fictional)'])->assertStatus(303);

        $this->assertSame(['patient_payment.create', 'patient_payment.update', 'patient_payment.post', 'patient_payment.reverse'],
            AuditLog::where('action', 'like', 'patient_payment.%')->orderBy('id')->pluck('action')->all());
        $fields = DB::table('audit_log_changes')->whereIn('audit_log_id', AuditLog::where('action', 'like', 'patient_payment.%')->pluck('id'))->distinct()->orderBy('field')->pluck('field')->all();
        $this->assertSame(['branch_id', 'changed_fields', 'financial_account_id', 'status'], $fields);
        $dump = (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['33.3', '12.35', 'wrong patient', 'pay-123', 'EXT-A'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $dump);
        }

        // % and _ are plain text, and a reference search finds the row.
        $this->getJson($url.'?q='.urlencode('%'))->assertJsonPath('total', 0);
        $this->getJson($url.'?q='.urlencode('_'))->assertJsonPath('total', 1);
        $this->getJson($url.'?q='.urlencode('A_1'))->assertJsonPath('total', 1);
        $this->getJson($url.'?q='.urlencode('A!1'))->assertJsonPath('total', 0);
        $this->withoutVite()->get($url.'?patient_q='.urlencode('%'))->assertInertia(fn (AssertableInertia $page) => $page->has('patients', 0));
    }

    public function test_the_page_gets_currency_decimals_and_a_user_without_access_sees_the_forbidden_page(): void
    {
        $f = $this->office(101);
        $this->data($f);
        $url = $this->url($f);
        $this->actingAs($this->staff($f));
        $this->withoutVite()->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('minorUnits.AFN', 2)->where('minorUnits.USD', 2));

        $this->actingAs($this->staff($f, []));
        $this->withoutVite()->get($url)->assertForbidden()->assertInertia(fn (AssertableInertia $page) => $page->component('errors/forbidden'));
    }

    public function test_another_clinic_cannot_read_or_change_a_real_payment(): void
    {
        $a = $this->office(101);
        $b = $this->office(102);
        $data = $this->data($a);
        $this->actingAs($this->staff($a))->postJson($this->url($a), $data)->assertStatus(303);
        $payment = PatientPayment::firstOrFail();
        $posted = $this->url($a, '/'.$payment->id);
        $this->actingAs($this->staff($a))->postJson("$posted/post")->assertStatus(303);

        // The other clinic's staff, at their own branch, on the real payment's id: nothing is found.
        $mine = $this->url($b, '/'.$payment->id);
        $staff = $this->staff($b);
        $this->actingAs($staff)->putJson($mine, ['amount' => '1'])->assertNotFound();
        $this->actingAs($staff)->postJson("$mine/post")->assertNotFound();
        $this->actingAs($staff)->patchJson("$mine/reverse", ['reversal_reason' => 'x'])->assertNotFound();
        $this->getJson($this->url($b))->assertJsonPath('total', 0)->assertDontSee($payment->receipt_no);
        // And at the first clinic's branch their grants do not apply.
        $this->getJson($this->url($a))->assertForbidden();
        $this->patchJson("$posted/reverse", ['reversal_reason' => 'x'])->assertForbidden();

        $payment->refresh();
        $this->assertSame('posted', $payment->status->value);
        $this->assertSame(1, DB::table('account_balances')->count());
        $this->assertEquals(12.35, DB::table('account_balances')->value('balance'));
    }

    public function test_demo_seed_is_repeatable(): void
    {
        $f = $this->office(101);
        $this->data($f);
        DB::table('clinics')->where('id', 101)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientPaymentSeeder::class);
        $this->seed(DemoPatientPaymentSeeder::class);
        $this->assertDatabaseCount('patient_payments', 1);
        $this->assertDatabaseHas('patient_payments', ['status' => 'pending', 'receipt_no' => 'DEMO-086']);
        $this->assertDatabaseCount('account_balances', 0);
    }
}
