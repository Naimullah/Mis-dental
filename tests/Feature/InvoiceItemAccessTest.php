<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicServices\ClinicService;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceItem;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Services\Finance\InvoiceCalculator;
use App\Services\Finance\InvoiceItemService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvoiceItemAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const INVOICES = [Permission::VIEW_INVOICES, Permission::CREATE_INVOICES, Permission::UPDATE_INVOICES, Permission::ISSUE_INVOICES, Permission::VOID_INVOICES];

    private const LINES = [Permission::VIEW_INVOICE_ITEMS, Permission::CREATE_INVOICE_ITEMS, Permission::UPDATE_INVOICE_ITEMS];

    private const TEETH = [Permission::VIEW_INVOICE_ITEM_TEETH, Permission::CREATE_INVOICE_ITEM_TEETH, Permission::UPDATE_INVOICE_ITEM_TEETH];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 04:00:00');
        foreach (['AFN' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('countries')->insertOrIgnore(['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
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
        $policy = DocumentNumberingPolicy::factory()->forClinic($clinic, $f['branch'])->state(['document_type' => 'invoice', 'prefix' => 'INV'])->create();
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>|null  $permissions
     */
    private function staff(array $f, ?array $permissions = null): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'ii_'.$user->id, 'name' => 'Billing staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions ?? [...self::INVOICES, ...self::LINES] as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** @param array<string, int> $f */
    private function invoice(array $f, User $user, string $currency = 'AFN'): int
    {
        $this->actingAs($user)->postJson("/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices", ['patient_id' => $f['patient'], 'currency_code' => $currency])->assertStatus(303);

        return (int) Invoice::query()->max('id');
    }

    /** @param array<string, int> $f */
    private function url(array $f, int $invoice, string $tail = ''): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices/{$invoice}/items".$tail;
    }

    private function tax(string $country = 'AF', string $rate = '10', ?string $to = null, string $code = 'VAT'): int
    {
        return DB::table('tax_codes')->insertGetId(['country_code' => $country, 'code' => $code, 'description' => 'Value tax', 'rate_percent' => $rate,
            'effective_from' => '2020-01-01', 'effective_to' => $to]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function manual(array $override = []): array
    {
        return $override + ['description_snapshot' => 'SECRETLINE cleaning', 'quantity' => '1', 'unit_price_snapshot' => '100'];
    }

    /** @param array<string, int> $f */
    private function procedure(array $f, string $fee = '1500.50'): int
    {
        $now = '2026-12-19 04:00:00';
        $session = TreatmentSession::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'plan_id' => null, 'created_by' => $f['user']])->moved(['in_progress'], $f['user'])->create();
        $id = DB::table('session_procedures')->insertGetId(['clinic_id' => $f['clinic'], 'session_id' => $session->id,
            'clinic_service_id' => ClinicService::factory()->create(['clinic_id' => $f['clinic'], 'display_name' => 'Filling'])->id, 'actual_fee' => $fee,
            'currency_code' => 'AFN', 'performed_at' => $now, 'status' => 'planned', 'created_by' => $f['user'], 'created_at' => $now, 'updated_at' => $now]);
        DB::table('session_procedures')->where('id', $id)->update(['status' => 'performed']);

        return $id;
    }

    /** @return array<int, string> subtotal, discount, tax, grand */
    private function totals(int $invoice): array
    {
        $i = Invoice::findOrFail($invoice);

        return [$i->subtotal_snapshot, $i->discount_total_snapshot, $i->tax_total_snapshot, $i->grand_total_snapshot];
    }

    public function test_calculation_rounds_half_up_to_the_currency_and_taxes_after_discount(): void
    {
        $calculator = app(InvoiceCalculator::class);
        $amounts = fn (string $q, string $p, string $d, ?string $r, int $m) => array_map('strval', $calculator->line($q, $p, $d, $r, $m));
        $this->assertSame(['gross' => '1.01', 'discount' => '0.00', 'tax' => '0.00', 'total' => '1.01'], $amounts('0.5', '2.01', '0', null, 2));
        $this->assertSame(['gross' => '300.00', 'discount' => '50.00', 'tax' => '5.00', 'total' => '255.00'], $amounts('3', '100', '50', '2', 2));
        $this->assertSame(['gross' => '51', 'discount' => '0', 'tax' => '3', 'total' => '54'], $amounts('0.5', '101', '0', '5', 0));
        $this->assertSame(['gross' => '1.125', 'discount' => '0.000', 'tax' => '0.056', 'total' => '1.181'], $amounts('1', '1.125', '0', '5', 3));
    }

    public function test_manual_and_procedure_lines_drive_the_totals_are_audited_and_issue(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        $tax = $this->tax();
        $procedure = $this->procedure($f);
        $post = fn (array $data) => $this->actingAs($user)->postJson($this->url($f, $invoice), $data);

        $post($this->manual(['quantity' => '3', 'line_discount_snapshot' => '50', 'tax_code_id' => $tax]))->assertStatus(303);
        $post(['procedure_id' => $procedure])->assertStatus(303);
        $this->assertSame(['1800.5000', '50.0000', '25.0000', '1775.5000'], $this->totals($invoice));
        [$manual, $billed] = InvoiceItem::query()->orderBy('id')->get()->all();
        $this->assertSame(['Filling', '1.0000', '1500.5000', '1500.5000'], [$billed->description_snapshot, $billed->quantity, $billed->unit_price_snapshot, $billed->line_total_snapshot]);

        $put = fn (InvoiceItem $line, array $data) => $this->actingAs($user)->putJson($this->url($f, $invoice, "/{$line->id}"), $data);
        $put($manual, $this->manual(['quantity' => '2', 'line_discount_snapshot' => '0', 'tax_code_id' => $tax]))->assertStatus(303);
        $put($manual, $this->manual(['quantity' => '2.0000', 'line_discount_snapshot' => '0.00', 'tax_code_id' => $tax]))->assertStatus(303);
        $put($billed, ['line_discount_snapshot' => '0.50'])->assertStatus(303);
        $put($manual, ['description_snapshot' => 'SECRETLINE cleaning', 'quantity' => '2', 'unit_price_snapshot' => '100'])->assertStatus(303);
        $this->assertSame([$tax, '20.0000'], [(int) $manual->fresh()->tax_code_id, $manual->fresh()->tax_amount_snapshot]);
        $this->assertSame(['1700.5000', '0.5000', '20.0000', '1720.0000'], $this->totals($invoice));

        $list = $this->actingAs($user)->getJson($this->url($f, $invoice))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 2);
        $this->assertStringContainsString('SECRETLINE', (string) $list->getContent());
        $this->actingAs($user)->getJson($this->url($f, $invoice, '?q=fill'))->assertJsonPath('total', 1);
        $this->actingAs($user)->getJson($this->url($f, $invoice, '?q=%25'))->assertJsonPath('total', 0);

        $this->actingAs($user)->postJson("/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/issue")->assertStatus(303);
        $this->assertSame('issued', Invoice::findOrFail($invoice)->status->value);

        $this->assertSame([2, 2, 0], [AuditLog::where('action', 'invoice_item.created')->count(), AuditLog::where('action', 'invoice_item.updated')->count(),
            AuditLog::where('action', 'invoice_item.removed')->count()]);
        $dump = (string) json_encode(DB::table('audit_log_changes')->get());
        foreach (['SECRETLINE', 'Filling', '1500.5', '1775.5'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $dump);
        }
    }

    public function test_billing_once_removal_and_the_billed_procedure_rule(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $first = $this->invoice($f, $user);
        $second = $this->invoice($f, $user);
        $procedure = $this->procedure($f);
        $service = app(InvoiceItemService::class);
        $branch = ClinicBranch::findOrFail($f['branch']);
        $this->assertSame([$procedure], array_column($service->billableProcedures($user, $branch, $first), 'id'));

        $this->actingAs($user)->postJson($this->url($f, $first), ['procedure_id' => $procedure])->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f, $first), ['procedure_id' => $procedure])->assertJsonValidationErrors('procedure_id');
        $this->actingAs($user)->postJson($this->url($f, $second), ['procedure_id' => $procedure])->assertJsonValidationErrors('procedure_id');
        $this->assertSame([], $service->billableProcedures($user, $branch, $second));

        $clinical = $this->staff($f, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES, Permission::VOID_SESSION_PROCEDURES]);
        $session = (int) DB::table('session_procedures')->where('id', $procedure)->value('session_id');
        $void = fn () => $this->actingAs($clinical)->patchJson("/clinics/61/branches/{$f['branch']}/treatment-sessions/{$session}/procedures/{$procedure}/void", ['reason' => 'Fictional']);
        $void()->assertStatus(422)->assertJsonValidationErrors(['status' => 'on an invoice']);
        try {
            DB::table('session_procedures')->where('id', $procedure)->update(['status' => 'entered_in_error']);
            $this->fail('Expected the database to refuse.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('billed procedure', $e->getMessage());
        }

        $line = InvoiceItem::sole();
        $this->actingAs($user)->deleteJson($this->url($f, $first, "/{$line->id}"))->assertStatus(303);
        $this->assertSame(['0.0000', '0.0000', '0.0000', '0.0000'], $this->totals($first));
        $this->assertSame(1, AuditLog::where('action', 'invoice_item.removed')->count());
        $this->actingAs($user)->postJson($this->url($f, $second), ['procedure_id' => $procedure])->assertStatus(303);
    }

    public function test_invalid_lines_are_refused_and_change_nothing(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        $foreignTax = $this->tax('PK', '5', null, 'PKT');
        $ended = $this->tax('AF', '5', '2026-12-19', 'OLD');
        $post = fn (array $data) => $this->actingAs($user)->postJson($this->url($f, $invoice), $data);

        foreach ([
            [['description_snapshot' => ''], 'description_snapshot'], [['description_snapshot' => '   '], 'description_snapshot'],
            [['quantity' => '0'], 'quantity'], [['quantity' => '-1'], 'quantity'], [['quantity' => '1.00001'], 'quantity'],
            [['unit_price_snapshot' => '1e3'], 'unit_price_snapshot'], [['unit_price_snapshot' => '10.001'], 'unit_price_snapshot'],
            [['line_discount_snapshot' => '100.01'], 'line_discount_snapshot'], [['unit_price_snapshot' => '99999999999', 'quantity' => '2'], 'unit_price_snapshot'],
            [['tax_code_id' => $foreignTax], 'tax_code_id'], [['tax_code_id' => $ended], 'tax_code_id'],
            [['line_total_snapshot' => '1'], 'request'], [['tax_amount_snapshot' => '1'], 'request'], [['invoice_id' => 9], 'request'],
        ] as [$override, $field]) {
            $post($this->manual($override))->assertJsonValidationErrors($field);
        }
        $post(['procedure_id' => $this->procedure($f), 'unit_price_snapshot' => '1'])->assertJsonValidationErrors('unit_price_snapshot');
        $post(['procedure_id' => 999999])->assertJsonValidationErrors('procedure_id');
        $this->assertSame(0, InvoiceItem::count());
        $this->assertSame(['0.0000', '0.0000', '0.0000', '0.0000'], $this->totals($invoice));

        $post($this->manual())->assertStatus(303);
        $line = InvoiceItem::sole();
        $this->actingAs($user)->patchJson("/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/void", ['reason' => 'x'])->assertStatus(303);
        $post($this->manual())->assertJsonValidationErrors('invoice');
        $this->actingAs($user)->putJson($this->url($f, $invoice, "/{$line->id}"), $this->manual(['quantity' => '2']))->assertJsonValidationErrors('invoice');
        $this->actingAs($user)->deleteJson($this->url($f, $invoice, "/{$line->id}"))->assertJsonValidationErrors('invoice');
        $this->assertSame(1, InvoiceItem::count());
    }

    public function test_issue_needs_lines_matching_totals_and_a_tax_code_that_still_applies(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        $issue = fn () => $this->actingAs($user)->postJson("/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/issue");

        DB::table('invoices')->where('id', $invoice)->update(['subtotal_snapshot' => 100, 'grand_total_snapshot' => 100]);
        $issue()->assertJsonValidationErrors(['invoice' => 'no lines']);
        $tax = $this->tax('AF', '10', '2026-12-20');
        $this->actingAs($user)->postJson($this->url($f, $invoice), $this->manual(['tax_code_id' => $tax]))->assertStatus(303);
        DB::table('invoices')->where('id', $invoice)->update(['subtotal_snapshot' => 200, 'grand_total_snapshot' => 210]);
        $issue()->assertJsonValidationErrors(['invoice' => 'do not match']);
        DB::table('invoices')->where('id', $invoice)->update(['subtotal_snapshot' => 100, 'grand_total_snapshot' => 110]);
        $this->travelTo('2026-12-21 04:00:00');
        $issue()->assertJsonValidationErrors(['invoice' => 'no longer applies']);
        $this->travelTo('2026-12-20 04:00:00');
        $issue()->assertStatus(303);
    }

    public function test_other_clinics_and_missing_permissions_are_refused(): void
    {
        $a = $this->office(61);
        $b = $this->office(62);
        $userA = $this->staff($a);
        $userB = $this->staff($b);
        $invoice = $this->invoice($a, $userA);
        $this->actingAs($userA)->postJson($this->url($a, $invoice), $this->manual())->assertStatus(303);
        $line = InvoiceItem::sole();
        $other = $this->invoice($b, $userB);

        $this->actingAs($userB)->getJson($this->url($a, $invoice))->assertForbidden();
        $this->actingAs($userB)->getJson($this->url($b, $invoice))->assertNotFound();
        $this->actingAs($userB)->postJson($this->url($b, $invoice), $this->manual())->assertNotFound();
        $this->actingAs($userB)->putJson($this->url($b, $other, "/{$line->id}"), $this->manual())->assertNotFound();
        $this->actingAs($userB)->deleteJson($this->url($b, $other, "/{$line->id}"))->assertNotFound();
        $this->actingAs($userB)->postJson($this->url($b, $other), ['procedure_id' => $this->procedure($a)])->assertJsonValidationErrors('procedure_id');

        $viewer = $this->staff($a, [Permission::VIEW_INVOICES, Permission::VIEW_INVOICE_ITEMS]);
        $this->actingAs($viewer)->getJson($this->url($a, $invoice))->assertOk();
        $this->actingAs($viewer)->postJson($this->url($a, $invoice), $this->manual())->assertForbidden();
        $this->actingAs($viewer)->putJson($this->url($a, $invoice, "/{$line->id}"), $this->manual())->assertForbidden();
        $this->actingAs($viewer)->deleteJson($this->url($a, $invoice, "/{$line->id}"))->assertForbidden();
        $this->actingAs($this->staff($a, self::INVOICES))->getJson($this->url($a, $invoice))->assertForbidden();
        $this->actingAs($this->staff($a, self::LINES))->getJson($this->url($a, $invoice))->assertForbidden();
        $this->assertSame(1, InvoiceItem::count());
        $this->expectException(ValidationException::class);
        app(InvoiceItemService::class)->create($userB, ClinicBranch::findOrFail($b['branch']), $other, ['procedure_id' => 999999]);
    }

    public function test_the_invoice_page_sends_lines_and_choices_by_permission_and_state(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        $this->tax();
        $procedure = $this->procedure($f);
        for ($i = 1; $i <= 11; $i++) {
            $this->actingAs($user)->postJson($this->url($f, $invoice), $this->manual(['description_snapshot' => "Line $i"]))->assertStatus(303);
        }
        $page = "/clinics/61/branches/{$f['branch']}/invoices?invoice={$invoice}";

        $this->actingAs($user)->get($page)->assertOk()->assertInertia(fn ($p) => $p->where('lines.total', 11)->has('lines.data', 10)
            ->where('procedures.0.id', $procedure)->where('taxCodes.0.code', 'VAT')->where('lineAbilities.create', true)->missing('filters.items_q'));
        $this->actingAs($user)->get($page.'&items_page=2')->assertInertia(fn ($p) => $p->has('lines.data', 1));
        $this->actingAs($user)->get($page.'&items_q=Line+11')->assertInertia(fn ($p) => $p->where('lines.total', 1)->where('lineQuery', 'Line 11'));

        $invoiceOnly = $this->staff($f, self::INVOICES);
        $this->actingAs($invoiceOnly)->get($page)->assertOk()->assertInertia(fn ($p) => $p->where('lines', null)->where('lineAbilities.view', false)
            ->where('procedures', [])->where('taxCodes', []));
        $viewer = $this->staff($f, [Permission::VIEW_INVOICES, Permission::VIEW_INVOICE_ITEMS]);
        $this->actingAs($viewer)->get($page)->assertInertia(fn ($p) => $p->where('lines.total', 11)->where('procedures', [])->where('taxCodes', []));

        $this->actingAs($user)->patchJson("/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/void", ['reason' => 'x'])->assertStatus(303);
        $this->actingAs($user)->get($page)->assertInertia(fn ($p) => $p->where('lines.total', 11)->where('procedures', [])->where('taxCodes', []));
    }

    public function test_accept_line_and_invoice_rounding_follow_the_currency_through_the_routes(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $tax = $this->tax('AF', '5');
        foreach ([
            'AFN' => ['0.5', '2.01', ['0.05', '1.06'], ['1.0100', '0.0000', '0.0500', '1.0600'], '1.001'],
            'JPY' => ['0.5', '101', ['3', '54'], ['51.0000', '0.0000', '3.0000', '54.0000'], '10.5'],
            'KWD' => ['1', '1.125', ['0.056', '1.181'], ['1.1250', '0.0000', '0.0560', '1.1810'], '1.0001'],
        ] as $currency => [$quantity, $price, [$lineTax, $lineTotal], $totals, $tooFine]) {
            $invoice = $this->invoice($f, $user, $currency);
            $data = $this->manual(['quantity' => $quantity, 'unit_price_snapshot' => $price, 'tax_code_id' => $tax]);
            $this->actingAs($user)->postJson($this->url($f, $invoice), ['unit_price_snapshot' => $tooFine] + $data)->assertJsonValidationErrors('unit_price_snapshot');
            $this->actingAs($user)->postJson($this->url($f, $invoice), $data)->assertStatus(303);
            $line = InvoiceItem::query()->where('invoice_id', $invoice)->sole();
            $this->assertEquals([(float) $lineTax, (float) $lineTotal], [(float) $line->tax_amount_snapshot, (float) $line->line_total_snapshot], $currency);
            $this->assertSame($totals, $this->totals($invoice), $currency);
        }
    }

    public function test_accept_create_and_update_are_audited_with_field_names_only(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        $this->actingAs($user)->postJson($this->url($f, $invoice), $this->manual())->assertStatus(303);
        $line = InvoiceItem::sole();
        $this->actingAs($user)->putJson($this->url($f, $invoice, "/{$line->id}"), $this->manual(['quantity' => '4']))->assertStatus(303);

        foreach (['created' => ['invoice_id'], 'updated' => ['invoice_id', 'line_total_snapshot', 'quantity']] as $event => $fields) {
            $log = AuditLog::where('action', 'invoice_item.'.$event)->sole();
            $this->assertSame([(string) $line->id, 61, $user->id], [(string) $log->entity_id, (int) $log->clinic_id, (int) $log->actor_id]);
            $changes = DB::table('audit_log_changes')->where('audit_log_id', $log->id)->orderBy('field')->pluck('field')->all();
            $this->assertSame($fields, $changes, $event);
        }
    }

    public function test_accept_only_a_billable_procedure_of_this_invoice_is_billed_and_voiding_frees_it(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $first = $this->invoice($f, $user);
        $dollars = $this->invoice($f, $user, 'JPY');
        $procedure = $this->procedure($f);
        $planned = $this->procedure($f);
        DB::table('session_procedures')->where('id', $planned)->update(['status' => 'entered_in_error']);
        $otherPatient = $this->invoice(['patient' => $f['patient2']] + $f, $user);
        $bill = fn (int $invoice, int $id) => $this->actingAs($user)->postJson($this->url($f, $invoice), ['procedure_id' => $id]);

        $bill($first, $planned)->assertJsonValidationErrors('procedure_id');
        $bill($dollars, $procedure)->assertJsonValidationErrors('procedure_id');
        $bill($otherPatient, $procedure)->assertJsonValidationErrors('procedure_id');
        $this->assertSame(0, InvoiceItem::count());

        $bill($first, $procedure)->assertStatus(303);
        $this->actingAs($user)->patchJson("/clinics/61/branches/{$f['branch']}/invoices/{$first}/void", ['reason' => 'x'])->assertStatus(303);
        $again = $this->invoice($f, $user);
        $bill($again, $procedure)->assertStatus(303);
        $this->assertSame(2, InvoiceItem::where('procedure_id', $procedure)->count());
    }

    public function test_accept_cross_clinic_urls_and_a_revoked_membership_are_denied(): void
    {
        $a = $this->office(61);
        $b = $this->office(62);
        $userA = $this->staff($a);
        $userB = $this->staff($b);
        $invoice = $this->invoice($a, $userA);

        $this->actingAs($userB)->getJson("/clinics/62/branches/{$a['branch']}/invoices/{$invoice}/items")->assertNotFound();
        $this->actingAs($userB)->postJson("/clinics/62/branches/{$a['branch']}/invoices/{$invoice}/items", $this->manual())->assertNotFound();

        DB::table('user_branch_memberships')->where('user_id', $userA->id)->update(['status' => 'revoked', 'ends_at' => now()->utc()->toDateTimeString()]);
        $this->actingAs($userA)->getJson($this->url($a, $invoice))->assertForbidden();
        $this->actingAs($userA)->postJson($this->url($a, $invoice), $this->manual())->assertForbidden();
        $this->assertSame(0, InvoiceItem::count());
    }

    public function test_changing_a_price_leaves_existing_invoices_unchanged(): void
    {
        // The price guard in the database reads the real clock, so this test cannot run on the frozen date.
        $this->travelBack();
        [$today, $tomorrow] = [now()->utc()->toDateString(), now()->utc()->addDay()->toDateString()];
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        $procedure = $this->procedure($f);
        $service = (int) DB::table('session_procedures')->where('id', $procedure)->value('clinic_service_id');
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $prices = "/platform/tenants/clinics/61/services/{$service}/prices";
        $price = fn (string $amount, string $from) => $this->actingAs($owner)
            ->post($prices, ['currency_code' => 'AFN', 'unit_price' => $amount, 'effective_from' => $from, 'effective_to' => null])
            ->assertSessionHasNoErrors();

        // The procedure was performed at the price in force, and is billed from it.
        $price('1500.50', $today);
        $this->actingAs($user)->postJson($this->url($f, $invoice), ['procedure_id' => $procedure])->assertStatus(303);
        $line = InvoiceItem::sole();
        $stored = [$line->unit_price_snapshot, $line->line_total_snapshot, $this->totals($invoice)];
        $this->assertSame(['1500.5000', '1500.5000'], [$stored[0], $stored[1]]);

        // A started price cannot be rewritten: it is ended and a new one follows.
        $first = (int) DB::table('clinic_service_prices')->where('clinic_service_id', $service)->value('id');
        $this->actingAs($owner)->patch("{$prices}/{$first}/end", ['effective_to' => $tomorrow])->assertSessionHasNoErrors();
        $price('9000', $tomorrow);
        $this->travelTo(now()->addDay());

        $now = fn () => [$line->fresh()->unit_price_snapshot, $line->fresh()->line_total_snapshot, $this->totals($invoice)];
        $this->assertSame($stored, $now());

        // Saving the line again recalculates from its own copy, not from the new price.
        $this->actingAs($user)->putJson($this->url($f, $invoice, "/{$line->id}"), ['line_discount_snapshot' => '0'])->assertStatus(303);
        $this->actingAs($user)->postJson("/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/issue")->assertStatus(303);
        $this->assertSame($stored, $now());
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    /** @return list<int> */
    private function linked(int $line): array
    {
        return array_values(array_map('intval', DB::table('invoice_item_teeth')->where('invoice_item_id', $line)->orderBy('tooth_id')->pluck('tooth_id')->all()));
    }

    public function test_teeth_are_set_with_the_line_or_alone_audited_by_id_and_removed_with_the_line(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f, [...self::INVOICES, ...self::LINES, ...self::TEETH]);
        $invoice = $this->invoice($f, $user);
        [$a, $b, $c] = [$this->tooth('11'), $this->tooth('16'), $this->tooth('55')];

        $this->actingAs($user)->postJson($this->url($f, $invoice), $this->manual(['tooth_ids' => [$b, $a]]))->assertStatus(303);
        $line = InvoiceItem::sole();
        $this->assertSame([$a, $b], $this->linked($line->id));

        // Only the teeth change: no line update is recorded.
        $this->actingAs($user)->putJson($this->url($f, $invoice, "/{$line->id}"), $this->manual(['tooth_ids' => [$b, $c]]))->assertStatus(303);
        $this->assertSame([$b, $c], $this->linked($line->id));
        $this->assertSame(0, AuditLog::where('action', 'invoice_item.updated')->count());

        $teeth = $this->url($f, $invoice, "/{$line->id}/teeth");
        $this->actingAs($user)->putJson($teeth, ['tooth_ids' => [$a]])->assertStatus(303);
        $this->actingAs($user)->putJson($teeth, ['tooth_ids' => [$a]])->assertStatus(303);
        $this->actingAs($user)->getJson($teeth)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('tooth_codes', ['11'])
            ->assertJsonPath('tooth_ids', [$a])->assertJsonPath('editable', true)->assertJsonCount(52, 'options');
        $this->actingAs($user)->getJson($this->url($f, $invoice))->assertJsonPath('data.0.tooth_codes', ['11']);
        $this->actingAs($user)->get("/clinics/61/branches/{$f['branch']}/invoices?invoice={$invoice}")
            ->assertInertia(fn ($p) => $p->where('lines.data.0.tooth_ids', [$a])->where('lines.data.0.tooth_codes', ['11']));

        $this->assertSame([4, 3], [AuditLog::where('action', 'invoice_item_tooth.added')->count(), AuditLog::where('action', 'invoice_item_tooth.removed')->count()]);
        $this->assertSame(['tooth_id'], DB::table('audit_log_changes')->whereIn('audit_log_id', AuditLog::where('action', 'like', 'invoice_item_tooth.%')->pluck('id'))->distinct()->pluck('field')->all());

        $page = "/clinics/61/branches/{$f['branch']}/invoices?invoice={$invoice}";
        $this->actingAs($user)->get($page)->assertInertia(fn ($p) => $p->has('toothOptions', 52)->where('toothAbilities', ['view' => true, 'create' => true, 'update' => true]));
        $viewer = $this->staff($f, [...self::INVOICES, ...self::LINES, Permission::VIEW_INVOICE_ITEM_TEETH]);
        $this->actingAs($viewer)->get($page)->assertInertia(fn ($p) => $p->where('toothOptions', [])->where('lines.data.0.tooth_codes', ['11']));
        $this->actingAs($this->staff($f))->get($page)->assertInertia(fn ($p) => $p->where('toothOptions', [])->missing('lines.data.0.tooth_codes'));

        $this->actingAs($user)->deleteJson($this->url($f, $invoice, "/{$line->id}"))->assertStatus(303);
        $this->assertSame([0, 0], [InvoiceItem::count(), DB::table('invoice_item_teeth')->count()]);
        $this->assertSame(4, AuditLog::where('action', 'invoice_item_tooth.removed')->count());
    }

    public function test_invoice_tooth_chooser_localizes_names_and_falls_back_when_a_translation_is_removed(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f, [...self::INVOICES, ...self::LINES, ...self::TEETH]);
        $invoice = $this->invoice($f, $user);
        $page = "/clinics/61/branches/{$f['branch']}/invoices?invoice={$invoice}";
        $id = $this->tooth('11');
        $english = DB::table('teeth')->where('id', $id)->value('tooth_name');
        foreach (['fa-AF' => 'دندان پیشین مرکزی بالا راست', 'ps-AF' => 'پورته ښی منځنی پرېکوونکی غاښ'] as $locale => $name) {
            DB::table('locales')->insertOrIgnore(['code' => $locale, 'english_name' => $locale, 'text_direction' => 'RTL', 'is_active' => true]);
            $key = ['locale_code' => $locale, 'tooth_id' => $id];
            DB::table('tooth_translations')->updateOrInsert($key, ['display_name' => $name, 'deleted_at' => null]);
            $this->actingAs($user)->withSession(['locale' => $locale])->get($page)
                ->assertInertia(fn ($p) => $p->where('direction', 'rtl')->has('toothOptions', 52)
                    ->where('toothOptions.0.id', $id)->where('toothOptions.0.tooth_name', $name));
            DB::table('tooth_translations')->where($key)->update(['deleted_at' => now()]);
            $this->withSession(['locale' => $locale])->get($page)
                ->assertInertia(fn ($p) => $p->where('toothOptions.0.tooth_name', $english));
        }
    }

    public function test_teeth_bad_input_billed_lines_and_issued_invoices_are_refused(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f, [...self::INVOICES, ...self::LINES, ...self::TEETH]);
        $invoice = $this->invoice($f, $user);
        $a = $this->tooth('11');
        $procedure = $this->procedure($f);
        $post = fn (array $data) => $this->actingAs($user)->postJson($this->url($f, $invoice), $data);

        foreach ([[$a, $a], [999999], ['x'], 'none', range(1, 53)] as $bad) {
            $post($this->manual(['tooth_ids' => $bad]))->assertStatus(422);
        }
        $post(['procedure_id' => $procedure, 'tooth_ids' => [$a]])->assertJsonValidationErrors('tooth_ids');
        $this->assertSame([0, 0], [InvoiceItem::count(), DB::table('invoice_item_teeth')->count()]);

        $post(['procedure_id' => $procedure])->assertStatus(303);
        $billed = InvoiceItem::sole();
        $teeth = $this->url($f, $invoice, "/{$billed->id}/teeth");
        $this->actingAs($user)->putJson($teeth, ['tooth_ids' => [$a]])->assertJsonValidationErrors('tooth_ids');
        $this->actingAs($user)->getJson($teeth)->assertJsonPath('editable', false)->assertJsonPath('options', []);
        $this->actingAs($user)->putJson($teeth, [])->assertJsonValidationErrors('tooth_ids');
        $this->actingAs($user)->putJson($teeth, ['tooth_ids' => [], 'x' => 1])->assertJsonValidationErrors('request');
        $this->actingAs($user)->getJson($teeth.'?x=1')->assertStatus(422);

        $post($this->manual(['tooth_ids' => [$a]]))->assertStatus(303);
        $manual = InvoiceItem::query()->whereNull('procedure_id')->sole();
        $this->actingAs($user)->postJson("/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/issue")->assertStatus(303);
        $this->actingAs($user)->putJson($this->url($f, $invoice, "/{$manual->id}/teeth"), ['tooth_ids' => []])->assertJsonValidationErrors('invoice');
        $this->actingAs($user)->getJson($this->url($f, $invoice, "/{$manual->id}/teeth"))->assertJsonPath('editable', false)->assertJsonPath('tooth_codes', ['11']);
        $this->assertSame([$a], $this->linked($manual->id));
    }

    public function test_teeth_need_their_own_permissions_and_stay_inside_the_clinic(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $full = $this->staff($f, [...self::INVOICES, ...self::LINES, ...self::TEETH]);
        $invoice = $this->invoice($f, $full);
        [$a, $b] = [$this->tooth('11'), $this->tooth('16')];
        $this->actingAs($full)->postJson($this->url($f, $invoice), $this->manual(['tooth_ids' => [$a]]))->assertStatus(303);
        $line = InvoiceItem::sole();
        $teeth = $this->url($f, $invoice, "/{$line->id}/teeth");
        $base = [...self::INVOICES, ...self::LINES];

        $none = $this->staff($f, $base);
        $this->actingAs($none)->getJson($teeth)->assertForbidden();
        $this->actingAs($none)->postJson($this->url($f, $invoice), $this->manual(['tooth_ids' => [$b]]))->assertForbidden();
        $this->actingAs($none)->getJson($this->url($f, $invoice))->assertOk()->assertJsonMissingPath('data.0.tooth_codes');

        $adder = $this->staff($f, [...$base, Permission::VIEW_INVOICE_ITEM_TEETH, Permission::CREATE_INVOICE_ITEM_TEETH]);
        $this->actingAs($adder)->putJson($teeth, ['tooth_ids' => [$b]])->assertForbidden();
        $remover = $this->staff($f, [...$base, Permission::VIEW_INVOICE_ITEM_TEETH, Permission::UPDATE_INVOICE_ITEM_TEETH]);
        $this->actingAs($remover)->putJson($teeth, ['tooth_ids' => [$a, $b]])->assertForbidden();
        $this->assertSame([$a], $this->linked($line->id));
        $this->actingAs($adder)->putJson($teeth, ['tooth_ids' => [$a, $b]])->assertStatus(303);
        $this->actingAs($remover)->putJson($teeth, ['tooth_ids' => [$a]])->assertStatus(303);

        // Removing a whole line needs only the line's own permission.
        $foreigner = $this->staff($other, [...self::INVOICES, ...self::LINES, ...self::TEETH]);
        $theirs = $this->invoice($other, $foreigner);
        $this->actingAs($foreigner)->getJson($teeth)->assertForbidden();
        $this->actingAs($foreigner)->putJson($this->url($other, $theirs, "/{$line->id}/teeth"), ['tooth_ids' => []])->assertNotFound();
        $this->actingAs($foreigner)->getJson($this->url($other, $theirs, "/{$line->id}/teeth"))->assertNotFound();
        $this->actingAs($none)->deleteJson($this->url($f, $invoice, "/{$line->id}"))->assertStatus(303);
        $this->assertSame(0, DB::table('invoice_item_teeth')->count());
    }

    public function test_a_tooth_audit_failure_rolls_back_the_line(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f, [...self::INVOICES, ...self::LINES, ...self::TEETH]);
        $invoice = $this->invoice($f, $user);
        DB::unprepared("CREATE TRIGGER fail_tooth_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'invoice_item_tooth.added' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");

        $this->actingAs($user)->postJson($this->url($f, $invoice), $this->manual(['tooth_ids' => [$this->tooth('11')]]))->assertStatus(500);

        $this->assertSame([0, 0], [InvoiceItem::count(), DB::table('invoice_item_teeth')->count()]);
        $this->assertSame(['0.0000', '0.0000', '0.0000', '0.0000'], $this->totals($invoice));
    }

    public function test_audit_failure_rolls_back_the_line_and_the_totals(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user);
        DB::unprepared("CREATE TRIGGER fail_item_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'invoice_item.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");

        $this->actingAs($user)->postJson($this->url($f, $invoice), $this->manual())->assertStatus(500);

        $this->assertSame(0, InvoiceItem::count());
        $this->assertSame(['0.0000', '0.0000', '0.0000', '0.0000'], $this->totals($invoice));
    }
}
