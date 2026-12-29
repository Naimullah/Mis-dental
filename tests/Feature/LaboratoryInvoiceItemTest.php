<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryInvoiceItem;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\LaboratoryInvoiceItemSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 153: the lines of a laboratory bill. */
final class LaboratoryInvoiceItemTest extends TestCase
{
    use BuildsBilledCases, BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private const URL = '/clinic/50/laboratory-invoices';

    private User $actor;

    private int $laboratory;

    private int $case;

    private int $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->grant(Permission::VIEW_LABORATORY_INVOICES, Permission::CREATE_LABORATORY_INVOICES, Permission::UPDATE_LABORATORY_INVOICES,
            Permission::APPROVE_LABORATORY_INVOICES, Permission::VOID_LABORATORY_INVOICES, Permission::VIEW_LABORATORY_INVOICE_ITEMS,
            Permission::CREATE_LABORATORY_INVOICE_ITEMS, Permission::UPDATE_LABORATORY_INVOICE_ITEMS);
        foreach (['AFN' => 2, 'JPY' => 0] as $code => $units) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $units, 'is_active' => true]);
        }
        $this->laboratory = DentalLaboratory::factory()->create(['clinic_id' => 50])->id;
        $this->case = $this->billedCase(50, $this->laboratory);
        $this->invoice = $this->bill('INV-1', '300');
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    private function bill(string $number, string $total, string $currency = 'AFN'): int
    {
        $this->post(self::URL, ['laboratory_id' => $this->laboratory, 'invoice_no' => $number, 'issued_on' => '2026-01-15',
            'currency_code' => $currency, 'total_amount' => $total])->assertSessionHasNoErrors();

        return (int) LaboratoryInvoice::where('invoice_no', $number)->value('id');
    }

    private function url(?int $invoice = null, string $rest = ''): string
    {
        return self::URL.'/'.($invoice ?? $this->invoice).'/items'.$rest;
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function line(array $over = []): array
    {
        return ['case_id' => $this->case, 'description' => 'Crown', 'quantity' => '2', 'unit_cost' => '150', ...$over];
    }

    public function test_create_update_and_remove_are_audited_without_the_description(): void
    {
        $this->post($this->url(), $this->line(['description' => 'Secret words', 'quantity' => '1.5', 'unit_cost' => '0.25']))->assertSessionHasNoErrors();
        $item = LaboratoryInvoiceItem::sole();
        // 1.5 x 0.25 = 0.375, half up to the currency's two decimals.
        $this->assertSame(['1.5000', '0.2500', '0.3800'], [$item->quantity, $item->unit_cost, $item->line_total]);
        $this->put($this->url(rest: "/{$item->id}"), $this->line(['description' => 'Other words']))->assertSessionHasNoErrors();
        $this->put($this->url(rest: "/{$item->id}"), $this->line(['description' => 'Other words']))->assertSessionHasNoErrors();
        $this->assertSame('300.0000', $item->refresh()->line_total);
        $this->delete($this->url(rest: "/{$item->id}"))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('laboratory_invoice_items', 0);

        $logs = AuditLog::where('entity_type', 'laboratory_invoice_item')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'removed'], $logs->map(fn (AuditLog $log) => str_replace('clinic.laboratory_invoice_item_', '', (string) $log->action))->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $changes = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        $this->assertStringNotContainsString('words', (string) $changes->toJson());
        $this->assertContains('300.0000', $changes->where('audit_log_id', $logs->last()->id)->pluck('old_value')->all());
    }

    public function test_only_a_sent_case_of_the_bills_laboratory_and_clinic_can_be_charged(): void
    {
        $other = DentalLaboratory::factory()->create(['clinic_id' => 50])->id;
        $this->ensureClinic(51);
        $foreignLaboratory = DentalLaboratory::factory()->create(['clinic_id' => 51])->id;
        foreach ([$this->billedCase(50, $this->laboratory, []), $this->billedCase(50, $other), $this->billedCase(51, $foreignLaboratory), 9999] as $case) {
            $this->post($this->url(), $this->line(['case_id' => $case]))->assertSessionHasErrors('case_id');
        }
        foreach (['clinic_id' => 51, 'line_total' => '1', 'laboratory_invoice_id' => 9] as $field => $value) {
            $this->post($this->url(), $this->line([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->assertDatabaseCount('laboratory_invoice_items', 0);
    }

    public function test_amounts_follow_the_invoice_currency(): void
    {
        foreach (['quantity' => ['0', '-1', 'x', '1.00001'], 'unit_cost' => ['-1', '1.001', '1e3', '']] as $field => $values) {
            foreach ($values as $value) {
                $this->post($this->url(), $this->line([$field => $value]))->assertSessionHasErrors($field);
            }
        }
        $yen = $this->bill('INV-J', '10', 'JPY');
        $this->post($this->url($yen), $this->line(['unit_cost' => '1.5']))->assertSessionHasErrors('unit_cost');
        $this->post($this->url($yen), $this->line(['quantity' => '1.5', 'unit_cost' => '3']))->assertSessionHasNoErrors();
        $this->assertSame('5.0000', LaboratoryInvoiceItem::sole()->line_total);
        // A free remake costs nothing.
        $this->post($this->url(), $this->line(['unit_cost' => '0']))->assertSessionHasNoErrors();
    }

    public function test_approval_needs_lines_that_add_up_and_then_freezes_them(): void
    {
        $approve = self::URL.'/'.$this->invoice.'/approve';
        $this->patch($approve)->assertSessionHasErrors('invoice');
        $this->post($this->url(), $this->line(['unit_cost' => '100']))->assertSessionHasNoErrors();
        $this->patch($approve)->assertSessionHasErrors('invoice');
        $this->post($this->url(), $this->line(['quantity' => '1', 'unit_cost' => '100']))->assertSessionHasNoErrors();

        // The bill keeps its laboratory, and its currency is checked against the lines again.
        $other = DentalLaboratory::factory()->create(['clinic_id' => 50])->id;
        $edit = ['laboratory_id' => $other, 'invoice_no' => 'INV-1', 'issued_on' => '2026-01-15', 'currency_code' => 'AFN', 'total_amount' => '300'];
        $this->put(self::URL.'/'.$this->invoice, $edit)->assertSessionHasErrors('laboratory_id');

        $this->patch($approve)->assertSessionHasNoErrors();
        $item = LaboratoryInvoiceItem::firstOrFail();
        $this->post($this->url(), $this->line())->assertSessionHasErrors('invoice');
        $this->put($this->url(rest: "/{$item->id}"), $this->line())->assertSessionHasErrors('invoice');
        $this->delete($this->url(rest: "/{$item->id}"))->assertSessionHasErrors('invoice');
        $this->patch(self::URL.'/'.$this->invoice.'/void', ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->delete($this->url(rest: "/{$item->id}"))->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('laboratory_invoice_items', 2);
    }

    public function test_a_line_entered_under_another_precision_must_be_saved_again_before_approval(): void
    {
        $this->post($this->url(), $this->line(['quantity' => '1', 'unit_cost' => '300.00']))->assertSessionHasNoErrors();
        $this->post($this->url(), $this->line(['quantity' => '1', 'unit_cost' => '0.50']))->assertSessionHasNoErrors();
        DB::table('currencies')->where('code', 'AFN')->update(['minor_units' => 0]);
        $this->patch(self::URL.'/'.$this->invoice.'/approve')->assertSessionHasErrors('invoice');
        $this->assertDatabaseHas('laboratory_invoices', ['id' => $this->invoice, 'status' => 'draft']);
    }

    public function test_the_list_shows_cases_without_patients_and_marks_a_case_billed_elsewhere(): void
    {
        $this->post($this->url(), $this->line())->assertSessionHasNoErrors();
        $second = $this->bill('INV-2', '10');
        $this->post($this->url($second), $this->line())->assertSessionHasNoErrors();
        $caseNo = (string) DB::table('laboratory_cases')->where('id', $this->case)->value('case_no');

        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->component('clinic/laboratory-invoices/items')
            ->has('items.data', 1)->where('items.data.0.case_no', $caseNo)->where('items.data.0.billed_elsewhere', true)
            ->where('invoice.lines_total', '300.00')->has('cases', 1)->missing('cases.0.patient_name')->missing('items.data.0.patient_id')
            ->where('abilities.create', true));
        $this->get($this->url().'?q='.strtolower($caseNo))->assertInertia(fn (Assert $page) => $page->has('items.data', 1));
        $this->get($this->url().'?q=%25')->assertInertia(fn (Assert $page) => $page->has('items.data', 0));

        // A void bill no longer counts.
        $this->patch(self::URL.'/'.$second.'/void', ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('items.data.0.billed_elsewhere', false));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('abilities.lines', true));
    }

    public function test_each_action_needs_its_permission_and_another_clinic_is_closed(): void
    {
        $this->post($this->url(), $this->line())->assertSessionHasNoErrors();
        $item = LaboratoryInvoiceItem::sole();
        $this->revoke(Permission::CREATE_LABORATORY_INVOICE_ITEMS);
        $this->post($this->url(), $this->line())->assertForbidden();
        $this->revoke(Permission::UPDATE_LABORATORY_INVOICE_ITEMS);
        $this->put($this->url(rest: "/{$item->id}"), $this->line())->assertForbidden();
        $this->delete($this->url(rest: "/{$item->id}"))->assertForbidden();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->has('cases', 0)->where('abilities.create', false));
        $this->revoke(Permission::VIEW_LABORATORY_INVOICE_ITEMS);
        $this->get($this->url())->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('abilities.lines', false));
        $this->grant(Permission::VIEW_LABORATORY_INVOICE_ITEMS, Permission::UPDATE_LABORATORY_INVOICE_ITEMS);
        $this->revoke(Permission::VIEW_LABORATORY_INVOICES);
        $this->get($this->url())->assertForbidden();
        $this->grant(Permission::VIEW_LABORATORY_INVOICES);

        $this->ensureClinic(51);
        $foreign = LaboratoryInvoice::factory()->create(['clinic_id' => 51, 'created_by' => $this->actor->id,
            'laboratory_id' => DentalLaboratory::factory()->create(['clinic_id' => 51])->id]);
        $this->get('/clinic/51/laboratory-invoices/'.$foreign->id.'/items')->assertForbidden();
        $this->get($this->url($foreign->id))->assertNotFound();
        $this->put($this->url($foreign->id, "/{$item->id}"), $this->line())->assertNotFound();
    }

    public function test_the_database_guards_lines_and_approval_and_a_failed_audit_changes_nothing(): void
    {
        $this->post($this->url(), $this->line(['quantity' => '1', 'unit_cost' => '100']))->assertSessionHasNoErrors();
        $row = (array) DB::table('laboratory_invoice_items')->sole();
        $table = fn () => DB::table('laboratory_invoice_items');
        $bill = fn () => DB::table('laboratory_invoices')->where('id', $this->invoice);
        $unsent = $this->billedCase(50, $this->laboratory, []);
        $other = DentalLaboratory::factory()->create(['clinic_id' => 50])->id;
        $refused = [
            fn () => $table()->insert([...$row, 'id' => 90, 'case_id' => $unsent]),
            fn () => $table()->insert([...$row, 'id' => 90, 'clinic_id' => 51]),
            fn () => $table()->update(['case_id' => $unsent]),
            fn () => $table()->update(['quantity' => 0]),
            fn () => $table()->update(['unit_cost' => 'x']),
            fn () => $table()->update(['id' => 90]),
            fn () => DB::statement('INSERT OR REPLACE INTO laboratory_invoice_items SELECT * FROM laboratory_invoice_items'),
            fn () => $bill()->update(['status' => 'approved', 'approved_by' => $this->actor->id]),
            fn () => $bill()->update(['laboratory_id' => $other]),
        ];
        foreach ($refused as $number => $write) {
            $this->assertRefused($write, $number);
        }
        $this->assertEquals($row, (array) $table()->sole());

        DB::unprepared("CREATE TRIGGER stop_line_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->post($this->url(), $this->line())->assertServerError();
        $this->delete($this->url(rest: "/{$row['id']}"))->assertServerError();
        $this->assertDatabaseCount('laboratory_invoice_items', 1);
        DB::unprepared('DROP TRIGGER stop_line_audit');

        $table()->update(['unit_cost' => 300, 'line_total' => 300]);
        $bill()->update(['status' => 'approved', 'approved_by' => $this->actor->id]);
        $this->assertRefused(fn () => $table()->delete(), 'delete');
        $this->assertRefused(fn () => $table()->update(['quantity' => 2]), 'update');
        $this->assertRefused(fn () => $table()->insert([...$row, 'id' => 91]), 'insert');
    }

    public function test_the_demo_seeder_is_idempotent(): void
    {
        LaboratoryInvoice::where('id', $this->invoice)->update(['invoice_no' => 'DEMO-INV']);
        $this->seed(LaboratoryInvoiceItemSeeder::class);
        $this->seed(LaboratoryInvoiceItemSeeder::class);
        $this->assertSame(['300.0000'], LaboratoryInvoiceItem::pluck('line_total')->all());
    }

    private function assertRefused(callable $write, int|string $label): void
    {
        try {
            $write();
            $this->fail("Forbidden write {$label} was accepted.");
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
