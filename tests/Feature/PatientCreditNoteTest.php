<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\Invoice;
use App\Models\Finance\PatientCreditNote;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\DemoPatientCreditNoteSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PatientCreditNoteTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const BILLING = [Permission::VIEW_INVOICES, Permission::CREATE_INVOICES, Permission::ISSUE_INVOICES, Permission::VOID_INVOICES,
        Permission::VIEW_INVOICE_ITEMS, Permission::CREATE_INVOICE_ITEMS, Permission::VIEW_PAYMENT_ALLOCATIONS,
        Permission::CREATE_PAYMENT_ALLOCATIONS, Permission::UPDATE_PAYMENT_ALLOCATIONS];

    private const NOTES = [Permission::VIEW_PATIENT_CREDIT_NOTES, Permission::CREATE_PATIENT_CREDIT_NOTES,
        Permission::UPDATE_PATIENT_CREDIT_NOTES, Permission::APPROVE_PATIENT_CREDIT_NOTES];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 04:00:00');
        foreach (['AFN' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    public function test_create_edit_approve_and_post_are_audited_and_leave_the_invoice_amounts(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '200');

        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '30', 'reason' => 'SECRETREASON refund'])->assertStatus(303);
        $note = PatientCreditNote::query()->firstOrFail();
        $this->assertSame(['CN-00001', 'draft', '30.0000', 'AFN', $maker->id], [$note->credit_note_no, $note->status->value, $note->amount, $note->currency_code, $note->created_by]);
        $url = $this->url($f, "/{$note->id}");
        $this->send($maker, 'put', $url, ['amount' => '40.5', 'reason' => 'SECRETREASON refund'])->assertStatus(303);
        $this->send($maker, 'put', $url, ['amount' => '40.50', 'reason' => 'SECRETREASON refund'])->assertStatus(303);
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($approver, 'patch', $url.'/post')->assertStatus(303);

        $note->refresh();
        $this->assertSame(['posted', $approver->id, $approver->id], [$note->status->value, $note->approved_by, $note->posted_by]);
        $this->assertNotNull($note->posted_at);
        $this->assertSame(['issued', '200.0000'], [Invoice::findOrFail($invoice)->status->value, Invoice::findOrFail($invoice)->grand_total_snapshot]);
        foreach (['created', 'updated', 'approved', 'posted'] as $event) {
            $log = AuditLog::where('action', 'patient_credit_note.'.$event)->sole();
            $this->assertTrue(app(AuditTrail::class)->verify($log), $event);
        }
        $dump = (string) json_encode(DB::table('audit_log_changes')->where('field', '<>', 'credit_note_no')->get(['field', 'old_value', 'new_value']));
        foreach (['SECRETREASON', '40.5', '30.0'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $dump);
        }
    }

    public function test_full_credit_marks_the_invoice_credited_and_nothing_more_is_possible(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        $this->posted($f, $maker, $approver, $invoice, '60');
        $this->posted($f, $maker, $approver, $invoice, '40');

        $this->assertSame('credited', Invoice::findOrFail($invoice)->status->value);
        $this->assertSame(['draft', 'issued', 'credited'], DB::table('invoice_events')->where('invoice_id', $invoice)->orderBy('id')->pluck('to_status')->all());
        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '1'])->assertJsonValidationErrors('credit_note');
    }

    public function test_payments_and_credits_share_the_invoice_total(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        $allocations = "/clinics/61/branches/{$f['branch']}/payment-allocations";
        $payment = $this->payment($f, $maker, '200');
        $this->send($maker, 'post', $allocations, ['payment_id' => $payment, 'invoice_id' => $invoice, 'applied_amount' => '50'])->assertStatus(303);
        $this->posted($f, $maker, $approver, $invoice, '30');
        $this->assertSame('partly_paid', Invoice::findOrFail($invoice)->status->value);

        $row = DB::table('payment_allocations')->value('id');
        $this->send($maker, 'put', "$allocations/$row", ['applied_amount' => '70.01', 'reason' => 'Too much'])->assertJsonValidationErrors('applied_amount');
        $this->assertDatabaseRefuses(fn () => DB::table('payment_allocations')->where('id', $row)->update(['applied_amount' => 71]));
        $this->assertDatabaseRefuses(fn () => DB::table('payment_allocations')->insert(['clinic_id' => 61, 'payment_id' => $payment,
            'invoice_id' => $invoice, 'applied_amount' => 21, 'currency_code' => 'AFN', 'applied_at' => now()->toIso8601String()]));
        $this->send($maker, 'put', "$allocations/$row", ['applied_amount' => '70', 'reason' => 'The rest'])->assertStatus(303);
        $this->assertSame('paid', Invoice::findOrFail($invoice)->status->value);

        // Credit on money already paid; the payment can still be corrected downwards afterwards.
        $this->posted($f, $maker, $approver, $invoice, '20');
        $this->assertSame('paid', Invoice::findOrFail($invoice)->status->value);
        // 50 is credited, so 60 paid still covers the invoice and 40 does not.
        foreach (['60' => 'paid', '40' => 'partly_paid'] as $amount => $status) {
            $this->send($maker, 'put', "$allocations/$row", ['applied_amount' => (string) $amount, 'reason' => 'Lower'])->assertStatus(303);
            $this->assertSame($status, Invoice::findOrFail($invoice)->status->value);
        }
    }

    public function test_a_credit_that_covers_the_rest_makes_a_part_paid_invoice_paid(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        $this->send($maker, 'post', "/clinics/61/branches/{$f['branch']}/payment-allocations",
            ['payment_id' => $this->payment($f, $maker, '70'), 'invoice_id' => $invoice, 'applied_amount' => '70'])->assertStatus(303);
        $this->posted($f, $maker, $approver, $invoice, '30');
        $this->assertSame('paid', Invoice::findOrFail($invoice)->status->value);
    }

    public function test_the_total_limit_the_number_and_the_void_rule(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '80'])->assertStatus(303);
        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '20.01'])->assertJsonValidationErrors('amount');
        $note = PatientCreditNote::query()->firstOrFail();
        $void = "/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/void";
        $this->send($maker, 'patch', $void, ['reason' => 'Test'])->assertJsonValidationErrors('invoice');
        $this->assertDatabaseRefuses(fn () => DB::table('invoices')->where('id', $invoice)->update(['status' => 'void']));

        $copy = (array) DB::table('patient_credit_notes')->first();
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->insert(['id' => null, 'amount' => 1] + $copy));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->insert(['id' => null, 'amount' => 21, 'credit_note_no' => 'X-1'] + $copy));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->insert(['id' => null, 'amount' => 1, 'credit_note_no' => 'X-2', 'patient_id' => $f['patient2']] + $copy));

        $this->send($maker, 'patch', $this->url($f, "/{$note->id}/cancel"))->assertStatus(303);
        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '100'])->assertStatus(303);
        $this->assertSame(['CN-00001', 'CN-00002'], PatientCreditNote::query()->orderBy('id')->pluck('credit_note_no')->all());
        $this->send($approver, 'patch', $this->url($f, '/'.PatientCreditNote::query()->max('id').'/cancel'))->assertStatus(303);
        $this->send($maker, 'patch', $void, ['reason' => 'Test'])->assertStatus(303);
    }

    public function test_invalid_moves_are_refused_by_the_service_and_the_database(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        $this->send($approver, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '10'])->assertStatus(303);
        $url = $this->url($f, '/'.PatientCreditNote::query()->value('id'));

        $this->send($maker, 'patch', $url.'/post')->assertJsonValidationErrors('credit_note');
        // Self-approval.
        $this->send($approver, 'patch', $url.'/approve')->assertJsonValidationErrors('credit_note');
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => '2026-12-20 04:00:00']));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->update(['status' => 'posted']));

        $this->send($maker, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($maker, 'patch', $url.'/approve')->assertJsonValidationErrors('credit_note');
        $this->send($maker, 'put', $url, ['amount' => '1'])->assertJsonValidationErrors('credit_note');
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->update(['amount' => 1]));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->delete());

        $this->send($maker, 'patch', $url.'/post')->assertStatus(303);
        foreach (['approve', 'post', 'cancel'] as $action) {
            $this->send($maker, 'patch', $url.'/'.$action)->assertJsonValidationErrors('credit_note');
        }
        $this->assertDatabaseRefuses(fn () => DB::table('patient_credit_notes')->update(['status' => 'cancelled']));
    }

    public function test_amounts_follow_the_currency_and_bad_input_is_refused(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        foreach ([['AFN', '1.005', '1.01'], ['JPY', '1.5', '2'], ['KWD', '1.0005', '1.125']] as [$currency, $bad, $good]) {
            $invoice = $this->issued($f, $user, '100', $currency);
            $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => $bad])->assertJsonValidationErrors('amount');
            $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => $good])->assertStatus(303);
        }
        $invoice = (int) Invoice::query()->max('id');
        foreach (['0', '-1', '1e2', '101', ''] as $value) {
            $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => $value])->assertJsonValidationErrors('amount');
        }
        $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '1', 'status' => 'posted'])->assertJsonValidationErrors('request');

        $draft = $this->draft($f, $user, '100');
        $this->send($user, 'post', $this->url($f), ['invoice_id' => $draft, 'amount' => '1'])->assertJsonValidationErrors('credit_note');

        DB::table('document_numbering_policies')->where('document_type', 'credit_note')->update(['is_active' => 0]);
        $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '1'])->assertJsonValidationErrors('credit_note');
        $this->assertSame(3, PatientCreditNote::query()->count());
    }

    public function test_other_clinics_branches_and_missing_permissions_are_refused(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $user = $this->staff($f);
        $stranger = $this->staff($other);
        $invoice = $this->issued($f, $user, '100');
        $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '10'])->assertStatus(303);
        $id = (int) PatientCreditNote::query()->value('id');

        $this->send($stranger, 'get', $this->url($f))->assertForbidden();
        $this->send($stranger, 'get', $this->url($other))->assertOk()->assertJsonPath('total', 0);
        $this->send($stranger, 'post', $this->url($other), ['invoice_id' => $invoice, 'amount' => '1'])->assertNotFound();
        $this->send($stranger, 'put', $this->url($other, "/{$id}"), ['amount' => '1'])->assertNotFound();
        foreach (['approve', 'post', 'cancel'] as $action) {
            $this->send($stranger, 'patch', $this->url($other, "/{$id}/{$action}"))->assertNotFound();
            $this->send($stranger, 'patch', $this->url($f, "/{$id}/{$action}"))->assertForbidden();
        }

        $viewer = $this->staff($f, [Permission::VIEW_PATIENT_CREDIT_NOTES]);
        $this->send($viewer, 'get', $this->url($f))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 1);
        $this->send($viewer, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '1'])->assertForbidden();
        $this->send($viewer, 'put', $this->url($f, "/{$id}"), ['amount' => '1'])->assertForbidden();
        foreach (['approve', 'post', 'cancel'] as $action) {
            $this->send($viewer, 'patch', $this->url($f, "/{$id}/{$action}"))->assertForbidden();
        }
        // Without the approve permission a draft can be cancelled, an approved note cannot.
        $clerk = $this->staff($f, [Permission::VIEW_PATIENT_CREDIT_NOTES, Permission::UPDATE_PATIENT_CREDIT_NOTES]);
        $this->send($this->staff($f), 'patch', $this->url($f, "/{$id}/approve"))->assertStatus(303);
        $this->send($clerk, 'patch', $this->url($f, "/{$id}/cancel"))->assertForbidden();
        $this->send($this->staff($f, []), 'get', $this->url($f))->assertForbidden();
        $this->assertSame('approved', PatientCreditNote::findOrFail($id)->status->value);
    }

    public function test_the_page_lists_searches_filters_and_offers_the_invoice(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->issued($f, $user, '100');
        $number = Invoice::findOrFail($invoice)->invoice_no;
        foreach (['10', '20'] as $amount) {
            $this->send($user, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => $amount, 'reason' => 'Why '.$amount])->assertStatus(303);
        }

        $this->actingAs($user)->withoutVite()->get($this->url($f)."?invoice={$number}&sort=amount&dir=asc")
            ->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/patient-credit-notes/index')
                ->has('notes.data', 2)->where('notes.data.0.amount', '10.0000')->where('notes.data.0.reason', 'Why 10')
                ->where('invoice.id', $invoice)->where('invoice.available', '70.0000')->where('can.approve', true)
                ->where('patientCreditNotesUrl', $this->url($f)));
        foreach (['q=CN-00002' => 1, 'q=PT-000001' => 2, 'status=posted' => 0, 'currency=afn' => 2, 'from=2026-12-21' => 0, 'to=2026-12-20' => 2] as $query => $total) {
            $this->send($user, 'get', $this->url($f).'?'.$query)->assertJsonPath('total', $total);
        }
        $this->send($user, 'get', $this->url($f).'?sort=reason')->assertJsonValidationErrors('sort');
    }

    public function test_a_failed_audit_rolls_the_note_and_the_invoice_back(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => '100'])->assertStatus(303);
        $url = $this->url($f, '/'.PatientCreditNote::query()->value('id'));
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        DB::unprepared("CREATE TRIGGER fail_credit_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'patient_credit_note.posted' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");

        $this->send($approver, 'patch', $url.'/post')->assertServerError();
        $this->assertSame('approved', PatientCreditNote::query()->sole()->status->value);
        $this->assertSame('issued', Invoice::findOrFail($invoice)->status->value);
    }

    public function test_the_demo_seeder_adds_one_draft_only_where_a_demo_invoice_is_issued(): void
    {
        $f = $this->office(61);
        DB::table('clinics')->where('id', 61)->update(['code' => 'DEMO-KABUL']);
        $user = $this->staff($f);

        $this->seed(DemoPatientCreditNoteSeeder::class);
        $this->assertSame(0, PatientCreditNote::query()->count());

        $this->issued($f, $user, '100');
        $this->seed(DemoPatientCreditNoteSeeder::class);
        $this->seed(DemoPatientCreditNoteSeeder::class);
        $this->assertSame('draft', PatientCreditNote::query()->sole()->status->value);
    }

    /** @return array<string, int> */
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
        foreach (['invoice' => ['prefix' => 'INV'], 'credit_note' => ['prefix' => 'CN', 'include_year' => false, 'number_width' => 5, 'reset_period' => 'never']] as $type => $values) {
            $policy = DocumentNumberingPolicy::factory()->forClinic($clinic, $f['branch'])->state(['document_type' => $type] + $values)->create();
            DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);
        }

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>|null  $notes  The credit note permissions, on top of billing; null gives all of them.
     */
    private function staff(array $f, ?array $notes = null): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'cn_'.$user->id, 'name' => 'Billing '.$user->id, 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ([...self::BILLING, ...$notes ?? self::NOTES] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** @param array<string, int> $f */
    private function draft(array $f, User $user, string $price, string $currency = 'AFN'): int
    {
        $base = "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices";
        $this->send($user, 'post', $base, ['patient_id' => $f['patient'], 'currency_code' => $currency])->assertStatus(303);
        $id = (int) Invoice::query()->max('id');
        $this->send($user, 'post', "{$base}/{$id}/items", ['description_snapshot' => 'Cleaning', 'quantity' => '1', 'unit_price_snapshot' => $price])->assertStatus(303);

        return $id;
    }

    /** @param array<string, int> $f */
    private function issued(array $f, User $user, string $price, string $currency = 'AFN'): int
    {
        $id = $this->draft($f, $user, $price, $currency);
        $this->send($user, 'post', "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices/{$id}/issue")->assertStatus(303);

        return $id;
    }

    /** @param array<string, int> $f */
    private function posted(array $f, User $maker, User $approver, int $invoice, string $amount): void
    {
        $this->send($maker, 'post', $this->url($f), ['invoice_id' => $invoice, 'amount' => $amount])->assertStatus(303);
        $url = $this->url($f, '/'.PatientCreditNote::query()->max('id'));
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($approver, 'patch', $url.'/post')->assertStatus(303);
    }

    /** @param array<string, int> $f */
    private function payment(array $f, User $user, string $amount): int
    {
        $row = PatientPayment::factory()->create(['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'], 'amount' => $amount,
            'payment_method' => PaymentMethod::factory()->create()->code, 'received_by' => $user->id,
            'financial_account_id' => FinancialAccount::factory()->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'],
                'legal_entity_id' => $f['entity'], 'created_by' => $f['user']])->id,
            'collected_at_branch_id' => $f['branch'], 'receipt_no' => 'R-1']);
        DB::table('patient_payments')->where('id', $row->id)->update(['status' => 'posted']);

        return $row->id;
    }

    /** @param array<string, int> $f */
    private function url(array $f, string $tail = ''): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/patient-credit-notes".$tail;
    }

    /** @param array<string, mixed> $data */
    private function send(User $user, string $method, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($user)->json(strtoupper($method), $url, $data);
    }

    private function assertDatabaseRefuses(callable $write): void
    {
        try {
            $write();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a write it must refuse.');
    }
}
