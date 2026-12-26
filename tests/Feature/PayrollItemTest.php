<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\Payroll;
use App\Models\Finance\PayrollItem;
use App\Models\Users\User;
use App\Policies\PayrollItemPolicy;
use App\Policies\PayrollPolicy;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\PayrollItemSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PayrollItemTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private User $actor;

    private Payroll $payroll;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(...array_values(PayrollPolicy::ACTIONS), ...array_values(PayrollItemPolicy::ACTIONS));
        $this->actingAs($this->actor);
        $this->payroll = $this->payroll(50);
        $this->url = '/clinic/50/payrolls/'.$this->payroll->id.'/items';
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->where('code', $code)->pluck('id'))->delete();
    }

    /** A draft payroll of 1000.00 for an assigned employee with an approved salary. */
    private function payroll(int $clinic): Payroll
    {
        $this->ensureClinic($clinic);
        DB::table('clinics')->where('id', $clinic)->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id') ?? DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'OTHER-'.$clinic,
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('clinic_branches')->where('clinic_id', $clinic)->value('id') ?? DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'code' => 'MAIN', 'name' => 'Main', 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => true, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
        DB::table('clinic_branches')->where('id', $branch)->update(['legal_entity_id' => $entity]);
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dept']);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead']);
        $employee = DB::table('employees')->insertGetId([
            'clinic_id' => $clinic, 'employee_no' => 'E-'.$clinic, 'first_name' => 'Test', 'last_name' => 'Person',
            'department_id' => $department, 'position_id' => $position, 'hire_date' => '2025-01-01', 'employment_type' => 'permanent', 'status' => 'active',
        ]);
        DB::table('employee_branch_assignments')->insert(['clinic_id' => $clinic, 'employee_id' => $employee, 'branch_id' => $branch,
            'position_id' => $position, 'starts_on' => '2025-01-01', 'is_primary' => true, 'status' => 'active']);
        DB::table('employee_salary_structures')->insert(['clinic_id' => $clinic, 'employee_id' => $employee, 'base_salary' => '900',
            'fixed_allowance' => '100', 'currency_code' => 'AFN', 'effective_from' => '2025-01-01', 'approved_by' => $this->actor->id]);
        $period = DB::table('payroll_periods')->insertGetId(['clinic_id' => $clinic, 'legal_entity_id' => $entity,
            'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'payment_due_on' => '2026-01-31', 'status' => 'open']);
        DB::table('payroll_periods')->where('id', $period)->update(['status' => 'processing']);

        return Payroll::factory()->create(['clinic_id' => $clinic, 'period_id' => $period, 'employee_id' => $employee, 'prepared_by' => $this->actor->id]);
    }

    private function add(string $type, string $amount, ?string $description = null): PayrollItem
    {
        $this->post($this->url, ['item_type' => $type, 'amount' => $amount, 'description' => $description])->assertSessionHasNoErrors();

        return PayrollItem::query()->latest('id')->firstOrFail();
    }

    /** @return array<int, string> */
    private function totals(): array
    {
        $payroll = $this->payroll->fresh();

        return [$payroll->gross_snapshot, $payroll->deduction_snapshot, $payroll->net_snapshot];
    }

    public function test_lines_are_rounded_recalculate_the_draft_and_are_audited_without_amounts(): void
    {
        $bonus = $this->add('bonus', '250.555');
        $this->assertSame('250.5600', $bonus->amount);
        $this->assertArrayNotHasKey('amount', $bonus->toArray());
        $deduction = $this->add('deduction', '100', 'One day absence');
        $this->assertSame(['1250.5600', '100.0000', '1150.5600'], $this->totals());

        $this->put("$this->url/$bonus->id", ['item_type' => 'overtime', 'amount' => '50', 'description' => 'Night shift'])->assertSessionHasNoErrors();
        $this->assertSame(['1050.0000', '100.0000', '950.0000'], $this->totals());
        $this->delete("$this->url/$deduction->id")->assertSessionHasNoErrors();
        $this->assertSame(['1050.0000', '0.0000', '1050.0000'], $this->totals());
        $this->assertDatabaseMissing('payroll_items', ['id' => $deduction->id]);

        $logs = AuditLog::query()->where('entity_type', 'payroll_item')->get();
        $this->assertEqualsCanonicalizing(['clinic.payroll_item_created', 'clinic.payroll_item_created', 'clinic.payroll_item_updated', 'clinic.payroll_item_removed'],
            $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'description', 'old_value' => 'One day absence']);
        $changes = json_encode(DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get(['old_value', 'new_value']), JSON_THROW_ON_ERROR);
        foreach (['250.5', '100.0', '1150'] as $amount) {
            $this->assertStringNotContainsString($amount, $changes);
        }
    }

    public function test_input_and_totals_are_validated(): void
    {
        $this->post($this->url, [])->assertSessionHasErrors(['item_type', 'amount']);
        $this->post($this->url, ['item_type' => 'loan', 'amount' => '1'])->assertSessionHasErrors('item_type');
        foreach (['0', '-1', 'abc', '1e3', '0.001'] as $bad) {
            $this->post($this->url, ['item_type' => 'bonus', 'amount' => $bad])->assertSessionHasErrors('amount');
        }
        $this->post($this->url, ['item_type' => 'deduction', 'amount' => '1'])->assertSessionHasErrors('description');
        $this->post($this->url, ['item_type' => 'deduction', 'amount' => '1000.01', 'description' => 'Too much'])->assertSessionHasErrors('amount');
        $this->post($this->url, ['item_type' => 'bonus', 'amount' => '1', 'payroll_id' => 9, 'commission_entry_id' => 1])
            ->assertSessionHasErrors(['payroll_id', 'commission_entry_id']);
        $this->post($this->url, ['item_type' => 'commission', 'commission_entry_id' => 999])->assertSessionHasErrors('commission_entry_id');
        $this->assertDatabaseCount('payroll_items', 0);

        // Removing an earning may not leave the deductions above the gross.
        $bonus = $this->add('bonus', '100');
        $this->add('deduction', '1050', 'Advance');
        $this->delete("$this->url/$bonus->id")->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('payroll_items', 2);
        $this->assertSame(['1100.0000', '1050.0000', '50.0000'], $this->totals());
    }

    public function test_lines_are_frozen_after_the_draft(): void
    {
        $item = $this->add('bonus', '10');
        $this->post('/clinic/50/payrolls/'.$this->payroll->id.'/approve')->assertSessionHasNoErrors();
        $this->post($this->url, ['item_type' => 'bonus', 'amount' => '1'])->assertSessionHasErrors('payroll');
        $this->put("$this->url/$item->id", ['item_type' => 'bonus', 'amount' => '1'])->assertSessionHasErrors('payroll');
        $this->delete("$this->url/$item->id")->assertSessionHasErrors('payroll');
        $this->assertSame(3, AuditLog::query()->where('result', 'failure')->where('action', 'like', 'clinic.payroll_item_%')->count());
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('editable', false)->has('items.data', 1));
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $other = $this->payroll(51);
        $line = PayrollItem::factory()->create(['clinic_id' => 51, 'payroll_id' => $other->id]);
        $foreign = "/clinic/50/payrolls/$other->id/items";
        $this->get($foreign)->assertNotFound();
        $this->post($foreign, ['item_type' => 'bonus', 'amount' => '1'])->assertNotFound();
        $this->put("$this->url/$line->id", ['item_type' => 'bonus', 'amount' => '1'])->assertNotFound();
        $this->delete("$this->url/$line->id")->assertNotFound();
        $this->get("/clinic/51/payrolls/$other->id/items")->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('items'));
        $this->assertDatabaseHas('payroll_items', ['id' => $line->id, 'amount' => 100]);
    }

    public function test_permissions_default_to_deny_and_need_the_amount_permission(): void
    {
        $item = $this->add('bonus', '10');
        $this->revoke('clinic.payroll_items.update');
        $this->put("$this->url/$item->id", ['item_type' => 'bonus', 'amount' => '1'])->assertForbidden();
        $this->delete("$this->url/$item->id")->assertForbidden();
        $this->revoke('clinic.payroll_items.create');
        $this->post($this->url, ['item_type' => 'bonus', 'amount' => '1'])->assertForbidden();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('abilities.create', false)->where('abilities.update', false));
        $this->revoke('clinic.payrolls.view_sensitive');
        $this->get($this->url)->assertForbidden();
        $this->get('/clinic/50/payrolls')->assertInertia(fn (Assert $page) => $page->where('abilities.lines', false));
    }

    public function test_list_search_filter_sort_and_pagination(): void
    {
        foreach (range(1, 20) as $number) {
            PayrollItem::factory()->create(['clinic_id' => 50, 'payroll_id' => $this->payroll->id, 'description' => sprintf('Line %02d', $number)]);
        }
        PayrollItem::factory()->create(['clinic_id' => 50, 'payroll_id' => $this->payroll->id, 'item_type' => 'allowance', 'description' => 'Transport 100%']);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('clinic/payrolls/items')
            ->where('items.total', 21)->has('items.data', 20)->where('items.data.0.description', 'Line 01')->where('editable', true));
        $this->get($this->url.'?page=2')->assertInertia(fn (Assert $page) => $page->has('items.data', 1));
        $this->get($this->url.'?sort=item_type&dir=asc')->assertInertia(fn (Assert $page) => $page->where('items.data.0.item_type', 'allowance'));
        $this->get($this->url.'?q=line%2007')->assertInertia(fn (Assert $page) => $page->where('items.total', 1));
        $this->get($this->url.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('items.total', 1));
        $this->get($this->url.'?type=deduction')->assertInertia(fn (Assert $page) => $page->where('items.total', 0));
    }

    public function test_database_guards_reject_invalid_lines(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(payroll_items)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'payroll_id', 'item_type', 'description', 'amount', 'commission_entry_id'], $columns);
        $id = $this->add('bonus', '10')->id;
        $other = $this->payroll(51);
        $row = ['clinic_id' => 50, 'payroll_id' => $this->payroll->id, 'item_type' => 'bonus', 'amount' => '5'];
        $table = fn () => DB::table('payroll_items')->where('id', $id);
        $reject = function (callable $write): void {
            try {
                $write();
                $this->fail('The database accepted an invalid payroll line write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('payroll_items', 1);
            }
        };

        $reject(fn () => DB::table('payroll_items')->insert(['amount' => '0'] + $row));
        $reject(fn () => DB::table('payroll_items')->insert(['item_type' => 'deduction'] + $row));
        $reject(fn () => DB::table('payroll_items')->insert(['item_type' => 'commission'] + $row));
        $reject(fn () => DB::table('payroll_items')->insert(['payroll_id' => $other->id] + $row));
        $reject(fn () => DB::table('payroll_items')->insertOrIgnore(['id' => $id] + $row));
        $reject(fn () => $table()->update(['payroll_id' => $other->id, 'clinic_id' => 51]));
        DB::table('payrolls')->where('id', $this->payroll->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);
        $reject(fn () => DB::table('payroll_items')->insert($row));
        $reject(fn () => $table()->update(['amount' => '1']));
        $reject(fn () => $table()->delete());
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(PayrollItemSeeder::class);
        $this->seed(PayrollItemSeeder::class);
        $this->assertDatabaseCount('payroll_items', 1);
        $this->assertSame(['1500.0000', '0.0000', '1500.0000'], $this->totals());
    }
}
