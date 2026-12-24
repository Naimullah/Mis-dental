<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Finance\Invoice;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class InvoiceAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_INVOICES, Permission::CREATE_INVOICES, Permission::UPDATE_INVOICES, Permission::ISSUE_INVOICES, Permission::VOID_INVOICES];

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

    /** @return array<string, int> A clinic branch ready to issue: entity, locale, time zone, numbering policy. */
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
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices".$tail;
    }

    /**
     * A draft made through the HTTP route.
     *
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function draft(array $f, User $user, array $override = [], float $total = 100): Invoice
    {
        $this->actingAs($user)->postJson($this->url($f), $override + ['patient_id' => $f['patient']])->assertStatus(303);
        $invoice = Invoice::query()->orderByDesc('id')->firstOrFail();
        // One line and its total, as the invoice line service would leave them.
        DB::table('invoice_items')->insert(['clinic_id' => $invoice->clinic_id, 'invoice_id' => $invoice->id, 'description_snapshot' => 'Line', 'quantity' => 1,
            'unit_price_snapshot' => $total, 'line_total_snapshot' => $total, 'created_by' => $user->id, 'created_at' => '2026-12-20 04:00:00', 'updated_at' => '2026-12-20 04:00:00']);
        DB::table('invoices')->where('id', $invoice->id)->update(['subtotal_snapshot' => $total, 'grand_total_snapshot' => $total]);

        return $invoice->refresh();
    }

    private function auditDump(): string
    {
        return (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
    }

    public function test_create_update_issue_and_void_succeed_and_are_audited_without_sensitive_text(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        DB::table('branch_settings')->insert(['clinic_id' => 61, 'branch_id' => $f['branch'], 'invoice_due_days' => 14]);

        $invoice = $this->draft($f, $user, ['notes' => 'SECRETNOTE first']);
        $this->assertSame([$f['branch'], $f['entity'], $f['patient'], 'AFN', 'draft', (int) $user->id],
            [$invoice->branch_id, $invoice->legal_entity_id, $invoice->patient_id, $invoice->currency_code, $invoice->status->value, $invoice->created_by]);
        $this->assertNull($invoice->invoice_no);

        $this->actingAs($user)->putJson($this->url($f, "/{$invoice->id}"), ['due_date' => null, 'notes' => 'SECRETNOTE second'])->assertStatus(303);
        $this->actingAs($user)->putJson($this->url($f, "/{$invoice->id}"), ['due_date' => null, 'notes' => 'SECRETNOTE second'])->assertStatus(303);
        $this->assertSame('SECRETNOTE second', $invoice->refresh()->notes);

        $this->actingAs($user)->postJson($this->url($f, "/{$invoice->id}/issue"))->assertStatus(303);
        $invoice->refresh();
        $this->assertSame(['issued', 'INV-2026-000001', '2026-12-21', '2027-01-04', 'en', 'Asia/Kabul', (int) $user->id], [$invoice->status->value,
            $invoice->invoice_no, $invoice->issue_date?->format('Y-m-d'), $invoice->due_date?->format('Y-m-d'), $invoice->issue_locale_code, $invoice->issue_time_zone, $invoice->issued_by]);

        $second = $this->draft($f, $user);
        $this->actingAs($user)->postJson($this->url($f, "/{$second->id}/issue"))->assertStatus(303);
        $this->assertSame('INV-2026-000002', $second->refresh()->invoice_no);

        $this->actingAs($user)->patchJson($this->url($f, "/{$invoice->id}/void"), ['reason' => 'SECRETREASON wrong patient'])->assertStatus(303);
        $this->assertSame('void', $invoice->refresh()->status->value);
        $this->assertSame('INV-2026-000001', $invoice->invoice_no);
        $this->assertSame(['draft', 'issued', 'void'], $invoice->events->map(fn ($e) => $e->to_status->value)->all());

        foreach (['invoice.created' => 2, 'invoice.updated' => 1, 'invoice.issued' => 2, 'invoice.voided' => 1] as $action => $count) {
            $this->assertSame($count, AuditLog::where('action', $action)->count(), $action);
        }
        $this->assertStringNotContainsString('SECRET', $this->auditDump());

        $list = $this->actingAs($user)->getJson($this->url($f))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 2);
        $this->assertStringNotContainsString('SECRET', (string) $list->getContent());
        $this->actingAs($user)->getJson($this->url($f, "/{$invoice->id}"))->assertOk()
            ->assertJsonPath('notes', 'SECRETNOTE second')->assertJsonPath('events.2.reason', 'SECRETREASON wrong patient');
    }

    public function test_search_and_filters_never_look_at_notes(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $first = $this->draft($f, $user, ['notes' => 'needle']);
        $this->draft($f, $user, ['patient_id' => $f['patient2'], 'currency_code' => 'usd']);
        $this->actingAs($user)->postJson($this->url($f, "/{$first->id}/issue"))->assertStatus(303);

        foreach (['q=needle' => 0, 'q=INV-2026' => 1, 'q=PT-000002' => 1, 'q=Patient1' => 1, 'q=%25' => 0, 'status=draft' => 1,
            'status=issued' => 1, 'currency_code=USD' => 1, 'from=2026-12-21' => 1, 'to=2026-12-20' => 0] as $query => $total) {
            $this->actingAs($user)->getJson($this->url($f, '?'.$query))->assertOk()->assertJsonPath('total', $total);
        }
        $this->actingAs($user)->getJson($this->url($f, '?sort=notes'))->assertStatus(422);
    }

    public function test_invalid_input_and_invalid_state_changes_are_refused_and_change_nothing(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $store = fn (array $data) => $this->actingAs($user)->postJson($this->url($f), $data + ['patient_id' => $f['patient']]);
        $store(['patient_id' => null])->assertJsonValidationErrors('patient_id');
        $store(['patient_id' => 999999])->assertJsonValidationErrors('patient_id');
        $store(['currency_code' => 'EUR'])->assertJsonValidationErrors('currency_code');
        $store(['due_date' => '2026-13-01'])->assertJsonValidationErrors('due_date');
        foreach (['invoice_no' => 'X-1', 'status' => 'issued', 'grand_total_snapshot' => 5, 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity']] as $field => $value) {
            $store([$field => $value])->assertJsonValidationErrors('request');
        }
        DB::statement('DROP TRIGGER IF EXISTS patients_guard_update'); // merging itself is not built yet
        DB::table('patients')->where('id', $f['patient3'])->update(['status' => 'merged']);
        $store(['patient_id' => $f['patient3']])->assertJsonValidationErrors('patient_id');
        $this->assertSame(0, Invoice::count());
        DB::table('patients')->where('id', $f['patient2'])->update(['status' => 'deceased']);
        $store(['patient_id' => $f['patient2']])->assertStatus(303);

        $zero = Invoice::sole();
        $issue = fn (int $id) => $this->actingAs($user)->postJson($this->url($f, "/{$id}/issue"));
        $issue($zero->id)->assertJsonValidationErrors('invoice');

        $past = $this->draft($f, $user, ['due_date' => '2026-12-20']);
        $issue($past->id)->assertJsonValidationErrors('due_date');

        $invoice = $this->draft($f, $user);
        $issue($invoice->id)->assertStatus(303);
        $issue($invoice->id)->assertJsonValidationErrors('invoice');
        $this->actingAs($user)->putJson($this->url($f, "/{$invoice->id}"), ['notes' => 'x'])->assertJsonValidationErrors('invoice');
        $void = fn (array $data) => $this->actingAs($user)->patchJson($this->url($f, "/{$invoice->id}/void"), $data);
        $void([])->assertJsonValidationErrors('reason');
        $void(['reason' => '   '])->assertJsonValidationErrors('reason');
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'partly_paid']);
        $void(['reason' => 'paid already'])->assertJsonValidationErrors('invoice');
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'issued']);
        $void(['reason' => 'ok'])->assertStatus(303);
        $void(['reason' => 'again'])->assertJsonValidationErrors('invoice');
        $issue($invoice->id)->assertJsonValidationErrors('invoice');
        $this->actingAs($user)->deleteJson($this->url($f, "/{$invoice->id}"))->assertStatus(405);
        $this->assertSame(1, AuditLog::where('action', 'invoice.issued')->count());
        $this->assertSame(1, AuditLog::where('action', 'invoice.voided')->count());
    }

    public function test_issue_needs_numbering_branch_details_and_a_free_number(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->draft($f, $user);
        $issue = fn () => $this->actingAs($user)->postJson($this->url($f, "/{$invoice->id}/issue"));
        $branch = fn () => DB::table('clinic_branches')->where('id', $f['branch']);

        DB::table('document_numbering_policies')->where('id', $f['policy'])->update(['is_active' => 0]);
        $issue()->assertJsonValidationErrors('invoice');
        DB::table('document_numbering_policies')->where('id', $f['policy'])->update(['is_active' => 1]);
        foreach (['time_zone', 'default_locale_code', 'legal_entity_id'] as $column) {
            $old = $branch()->value($column);
            $branch()->update([$column => null]);
            $issue()->assertJsonValidationErrors('invoice');
            $branch()->update([$column => $old]);
        }
        $this->assertNull($invoice->refresh()->invoice_no);
        $this->assertSame(0, DB::table('document_number_sequences')->count());
        $issue()->assertStatus(303);
        $this->assertSame('INV-2026-000001', $invoice->refresh()->invoice_no);
        $this->assertNull($invoice->due_date);
    }

    public function test_other_clinics_and_branches_cannot_be_reached_or_linked(): void
    {
        $a = $this->office(61);
        $b = $this->office(62);
        $userA = $this->staff($a);
        $userB = $this->staff($b);
        $invoice = $this->draft($a, $userA);

        $this->actingAs($userA)->postJson($this->url($a), ['patient_id' => $b['patient']])->assertJsonValidationErrors('patient_id');
        $this->actingAs($userB)->getJson($this->url($a))->assertForbidden();
        $this->actingAs($userB)->getJson($this->url($b))->assertOk()->assertJsonPath('total', 0);
        foreach ([['getJson', "/{$invoice->id}", []], ['putJson', "/{$invoice->id}", ['notes' => 'x']],
            ['postJson', "/{$invoice->id}/issue", []], ['patchJson', "/{$invoice->id}/void", ['reason' => 'x']]] as [$method, $tail, $data]) {
            $response = $method === 'getJson' ? $this->actingAs($userB)->getJson($this->url($b, $tail)) : $this->actingAs($userB)->{$method}($this->url($b, $tail), $data);
            $response->assertNotFound();
        }

        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 61, 'code' => 'B2', 'name' => 'Second', 'status' => 'draft', 'legal_entity_id' => $a['entity']]);
        $second = ['branch' => $other] + $a;
        $userOther = $this->staff($second);
        $this->actingAs($userOther)->getJson($this->url($second, "/{$invoice->id}"))->assertNotFound();
        $this->actingAs($userOther)->getJson($this->url($a))->assertForbidden();
        // A patient registered at the first branch, with no access grant, is not this branch's patient.
        $this->actingAs($userOther)->postJson($this->url($second), ['patient_id' => $a['patient']])->assertJsonValidationErrors('patient_id');
        $this->assertSame('draft', $invoice->refresh()->status->value);
        $this->assertSame(1, Invoice::count());
    }

    public function test_each_action_needs_its_own_permission_and_default_is_deny(): void
    {
        $f = $this->office(61);
        $invoice = $this->draft($f, $this->staff($f));
        $viewer = $this->staff($f, [Permission::VIEW_INVOICES]);
        $this->actingAs($viewer)->getJson($this->url($f))->assertOk();
        $this->actingAs($viewer)->postJson($this->url($f), ['patient_id' => $f['patient']])->assertForbidden();
        $this->actingAs($viewer)->putJson($this->url($f, "/{$invoice->id}"), ['notes' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->postJson($this->url($f, "/{$invoice->id}/issue"))->assertForbidden();
        $this->actingAs($viewer)->patchJson($this->url($f, "/{$invoice->id}/void"), ['reason' => 'x'])->assertForbidden();

        $noView = $this->staff($f, array_values(array_diff(self::ALL, [Permission::VIEW_INVOICES])));
        $this->actingAs($noView)->getJson($this->url($f))->assertForbidden();
        $this->actingAs($noView)->postJson($this->url($f), ['patient_id' => $f['patient']])->assertForbidden();
        $this->actingAs($this->staff($f, []))->getJson($this->url($f))->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->getJson($this->url($f))->assertForbidden();
        $this->assertSame(1, Invoice::count());
        $this->assertSame('draft', $invoice->refresh()->status->value);
    }

    public function test_the_page_gets_its_data_patient_lookup_and_open_invoice_and_refuses_others(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->draft($f, $user, ['notes' => 'SECRETNOTE']);

        $this->actingAs($user)->get($this->url($f))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('clinic/invoices/index', false)->where('canCreate', true)->where('selected', null)->has('invoices.data', 1)
            ->has('patients', 3)->where('invoicesUrl', $this->url($f))->where('minorUnits.AFN', 2));

        $page = $this->actingAs($user)->get($this->url($f, "?invoice={$invoice->id}&patient_q=PT-000002&status=draft"));
        $page->assertInertia(fn (AssertableInertia $p) => $p->where('selected.notes', 'SECRETNOTE')->has('selected.events', 1)
            ->has('patients', 1)->where('patients.0.patient_no', 'PT-000002')->where('filters', ['status' => 'draft']));
        $this->assertStringNotContainsString('patient_q=', (string) json_encode($page->viewData('page')['props']['invoices']));

        $viewer = $this->staff($f, [Permission::VIEW_INVOICES]);
        $this->actingAs($viewer)->get($this->url($f))->assertInertia(fn (AssertableInertia $p) => $p->where('patients', [])->where('canCreate', false));
        $this->actingAs($this->staff($f, []))->get($this->url($f))->assertForbidden()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('errors/forbidden'));
        $this->actingAs($user)->get($this->url($f, '?invoice=999999'))->assertNotFound();
    }

    public function test_a_number_already_used_in_the_clinic_is_refused_and_takes_nothing(): void
    {
        $f = $this->office(61);
        $first = $this->draft($f, $this->staff($f));
        $this->actingAs($this->staff($f))->postJson($this->url($f, "/{$first->id}/issue"))->assertStatus(303);

        // A second branch whose own policy prints the same numbers.
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 61, 'code' => 'B2', 'name' => 'Second', 'status' => 'draft',
            'legal_entity_id' => $f['entity'], 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'time_zone' => 'Asia/Kabul']);
        $policy = DocumentNumberingPolicy::factory()->forClinic(61, $other)->state(['document_type' => 'invoice', 'prefix' => 'INV'])->create();
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);
        $patient = DB::table('patients')->insertGetId(['clinic_id' => 61, 'patient_no' => 'PT-000099', 'registered_at_branch_id' => $other,
            'first_name' => 'Demo', 'last_name' => 'Second', 'birth_date_precision' => 'unknown', 'status' => 'active', 'created_by' => $f['user'],
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        $second = ['branch' => $other, 'patient' => $patient] + $f;
        $user = $this->staff($second);
        $invoice = $this->draft($second, $user);

        $this->actingAs($user)->postJson($this->url($second, "/{$invoice->id}/issue"))->assertJsonValidationErrors('invoice');

        $this->assertNull($invoice->refresh()->invoice_no);
        $this->assertSame('draft', $invoice->status->value);
        $this->assertSame(1, DB::table('document_number_sequences')->count());
        $this->assertSame(1, AuditLog::where('action', 'invoice.issued')->count());
    }

    public function test_an_ended_membership_or_a_closed_branch_gives_no_access(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->draft($f, $user);
        DB::table('user_branch_memberships')->where('user_id', $user->id)->update(['status' => 'suspended']);
        $this->actingAs($user)->getJson($this->url($f))->assertForbidden();
        $this->actingAs($user)->postJson($this->url($f, "/{$invoice->id}/issue"))->assertForbidden();

        DB::table('user_branch_memberships')->where('user_id', $user->id)->update(['status' => 'active']);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['status' => 'closed']);
        $this->actingAs($user)->postJson($this->url($f, "/{$invoice->id}/issue"))->assertForbidden();
        $this->assertSame('draft', $invoice->refresh()->status->value);
    }

    public function test_audit_failure_rolls_back_the_issue_and_its_number(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->draft($f, $user);
        DB::unprepared("CREATE TRIGGER fail_invoice_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'invoice.issued' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");

        $this->actingAs($user)->postJson($this->url($f, "/{$invoice->id}/issue"))->assertStatus(500);

        $this->assertSame('draft', $invoice->refresh()->status->value);
        $this->assertNull($invoice->invoice_no);
        $this->assertSame(1, DB::table('invoice_events')->count());
        $this->assertSame(0, DB::table('document_number_sequences')->count());
        $this->assertTrue(Schema::hasTable('invoices'));
    }
}
