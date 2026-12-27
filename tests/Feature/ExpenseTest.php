<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\Expense;
use App\Models\Finance\JournalEntry;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\ExpenseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ExpenseTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/expenses';

    private const CODES = ['clinic.expenses.view', 'clinic.expenses.create', 'clinic.expenses.update', 'clinic.expenses.approve', 'clinic.expenses.void'];

    private User $actor;

    private int $branch;

    private int $second;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant('clinic_admin', ...self::CODES);
        $this->actingAs($this->actor);
        $this->branch = (int) DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->second = $this->branch(50, 'TWO');
        $this->category = $this->category(50, 'RENT');
    }

    private function grant(string $role, string ...$codes): void
    {
        $id = DB::table('roles')->where(['scope' => 'clinic', 'code' => $role])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function branch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en',
            'legal_entity_id' => $this->legalEntity($clinic),
        ]);
    }

    private function legalEntity(int $clinic): int
    {
        $id = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id');

        return (int) ($id ?? DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'OTHER-'.$clinic,
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function category(int $clinic, string $code): int
    {
        return DB::table('expense_categories')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => ucfirst(strtolower($code))]);
    }

    /** A user with a role at one branch only, who is not a clinic administrator. */
    private function branchUser(int $branch, string ...$codes): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        $role = DB::table('roles')->insertGetId(['code' => 'exp_'.$user->id, 'name' => 'Expense '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->actor->id]);
        $this->grant('exp_'.$user->id, ...$codes);

        return $user;
    }

    /** @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + [
            'branch_id' => $this->branch, 'category_id' => $this->category, 'title' => 'Building rent',
            'expense_no' => 'E-001', 'expense_date' => '2026-12-26', 'currency_code' => 'AFN', 'amount' => '100.125',
        ];
    }

    /** @param array<string,mixed> $overrides */
    private function expense(array $overrides = []): Expense
    {
        return Expense::factory()->create($overrides + ['clinic_id' => 50, 'branch_id' => $this->branch, 'category_id' => $this->category, 'created_by' => $this->actor->id]);
    }

    private function supplier(int $clinic): int
    {
        return DB::table('suppliers')->insertGetId(['clinic_id' => $clinic, 'supplier_code' => 'S1', 'legal_name' => 'Office Ltd', 'contact_name' => 'Manager', 'country_code' => 'AF']);
    }

    private function account(int $clinic, string $class = 'expense'): int
    {
        return DB::table('chart_of_accounts')->insertGetId(['clinic_id' => $clinic, 'account_class' => $class, 'code' => $class, 'name' => 'Office', 'normal_balance' => 'debit']);
    }

    public function test_create_update_rounding_and_signed_audit(): void
    {
        $data = $this->input(['supplier_id' => $this->supplier(50), 'account_id' => $this->account(50)]);
        $this->post(self::URL, $data)->assertRedirect()->assertSessionHasNoErrors();
        $row = Expense::sole();
        $this->assertSame(['100.1300', 'recorded', $this->actor->id, null], [$row->amount, $row->status->value, $row->created_by, $row->journal_entry_id]);
        DB::table('currencies')->insert(['code' => 'JPY', 'english_name' => 'Yen', 'minor_units' => 0, 'is_active' => true]);
        $this->put(self::URL.'/'.$row->id, ['title' => 'Office rent', 'currency_code' => 'JPY', 'amount' => '125.5'] + $data)->assertSessionHasNoErrors();
        $this->assertSame('126.0000', $row->refresh()->amount);
        $logs = AuditLog::query()->where('entity_type', 'expense')->get();
        $this->assertEqualsCanonicalizing(['clinic.expense_created', 'clinic.expense_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id, 'field' => 'budget_check', 'new_value' => 'unavailable']);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'currency_code', 'old_value' => 'AFN', 'new_value' => 'JPY']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'amount_input', 'new_value' => '100.125']);
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->has('accounts', 1)->has('suppliers', 1)->where('expenses.data.0.amount', '126.0000'));
    }

    public function test_invalid_input_and_duplicate_numbers_are_refused(): void
    {
        foreach (['status' => 'paid', 'approved_by' => 1, 'created_by' => 1, 'clinic_id' => 51, 'journal_entry_id' => 1, 'expense_date' => '2026-02-30', 'title' => ' ',
            'expense_no' => str_repeat('X', 41), 'account_id' => $this->account(50, 'asset'), 'category_id' => 999, 'currency_code' => 'ZZZ'] as $key => $value) {
            $this->post(self::URL, $this->input([$key => $value]))->assertSessionHasErrors($key);
        }
        foreach (['0.001', '-1', '1e3', '1.00001', '999999999999999.9999'] as $value) {
            $this->post(self::URL, $this->input(['amount' => $value]))->assertSessionHasErrors('amount');
        }
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $row = Expense::sole();
        $this->put(self::URL.'/'.$row->id, $this->input(['expense_no' => 'OTHER']))->assertSessionHasErrors('expense_no');
        $this->post(self::URL, $this->input())->assertSessionHasErrors('expense_no');
        $this->delete(self::URL.'/'.$row->id)->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('expense_no');
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_named_transitions_and_invalid_moves(): void
    {
        $row = $this->expense();
        $url = self::URL.'/'.$row->id;
        $this->post("$url/approve", ['status' => 'paid'])->assertSessionHasErrors('status');
        $this->post("$url/approve")->assertSessionHasNoErrors();
        $this->assertSame(['approved', $this->actor->id], [$row->refresh()->status->value, $row->approved_by]);
        $this->post("$url/approve")->assertSessionHasErrors('expense');
        $this->post("$url/reject", ['reason' => 'Wrong'])->assertSessionHasErrors('expense');
        $this->delete($url)->assertSessionHasErrors('expense');
        $this->put($url, $this->input())->assertSessionHasErrors('expense');
        $this->post("$url/void")->assertSessionHasErrors('reason');
        $this->post("$url/void", ['reason' => 'Cancelled'])->assertSessionHasNoErrors();
        $this->assertSame('void', $row->refresh()->status->value);
        $this->post("$url/void", ['reason' => 'Again'])->assertSessionHasErrors('expense');
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason', 'new_value' => 'Cancelled']);
        $row = $this->expense();
        $url = self::URL.'/'.$row->id;
        $this->post("$url/reject", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->post("$url/approve")->assertSessionHasErrors('expense');
        $this->delete($url)->assertSessionHasNoErrors();
        $this->post("$url/restore")->assertSessionHasNoErrors();
        $this->assertSame('rejected', $row->refresh()->status->value);
        $this->post(self::URL.'/'.$this->expense()->id.'/void', ['reason' => 'Error'])->assertSessionHasNoErrors();
        foreach (['approved', 'rejected', 'voided', 'archived', 'restored'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.expense_'.$action]);
        }
    }

    public function test_archiving_holds_protection_dependencies_and_restore_revalidation(): void
    {
        $row = $this->expense();
        $url = self::URL.'/'.$row->id;
        config(['expenses.held_ids' => [$row->id]]);
        $this->delete($url)->assertSessionHasErrors('expense');
        config(['expenses.held_ids' => [], 'expenses.protected_codes.50' => [$row->expense_no]]);
        $this->delete($url)->assertSessionHasErrors('expense');
        config(['expenses.protected_codes.50' => []]);
        // SQLite schema discovery looks in the main in-memory database.
        DB::statement('CREATE TABLE expense_payments (clinic_id INTEGER, expense_id INTEGER)');
        DB::table('expense_payments')->insert(['clinic_id' => 50, 'expense_id' => $row->id]);
        $this->delete($url)->assertSessionHasErrors('expense');
        $this->post("$url/void", ['reason' => 'Cancelled'])->assertSessionHasErrors('expense');
        DB::statement('DROP TABLE expense_payments');
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($row);
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->where('expenses.total', 0));
        $this->get(self::URL.'?state=archived')->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.actions', ['restore']));
        DB::table('expense_categories')->where('id', $this->category)->update(['is_active' => false]);
        $this->post("$url/restore")->assertSessionHasErrors('category_id');
        DB::table('expense_categories')->where('id', $this->category)->update(['is_active' => true]);
        $this->post("$url/restore")->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($row);
        $this->post("$url/restore")->assertSessionHasErrors('expense');
    }

    public function test_other_clinics_are_isolated_and_their_references_rejected(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $branch = $this->branch(51, 'OTHER');
        $category = $this->category(51, 'RENT');
        $row = $this->expense(['clinic_id' => 51, 'branch_id' => $branch, 'category_id' => $category, 'expense_no' => 'E-001']);
        $this->post(self::URL, $this->input(['branch_id' => $branch]))->assertForbidden();
        foreach (['category_id' => $category, 'supplier_id' => $this->supplier(51), 'account_id' => $this->account(51)] as $key => $value) {
            $this->post(self::URL, $this->input([$key => $value]))->assertSessionHasErrors($key);
        }
        $this->get('/clinic/51/expenses')->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->where('expenses.total', 0)->has('accounts', 0)->has('suppliers', 0));
        $this->put(self::URL.'/'.$row->id, $this->input())->assertNotFound();
        $this->post(self::URL.'/'.$row->id.'/approve')->assertNotFound();
        $this->delete(self::URL.'/'.$row->id)->assertNotFound();
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
    }

    public function test_default_deny_and_branch_bound_permissions(): void
    {
        $mine = $this->expense();
        $other = $this->expense(['branch_id' => $this->second]);
        $this->actingAs($this->branchUser($this->branch))->get(self::URL)->assertForbidden();
        $this->post(self::URL, [])->assertForbidden();
        $this->actingAs($this->branchUser($this->branch, self::CODES[0]));
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->where('expenses.total', 1)->has('branches', 1)->has('expenses.data.0.actions', 0));
        $this->put(self::URL.'/'.$mine->id, $this->input())->assertForbidden();
        $this->post(self::URL.'/'.$mine->id.'/approve')->assertForbidden();
        $this->actingAs($this->branchUser($this->branch, ...self::CODES));
        $this->get(self::URL.'?branch='.$this->second)->assertInertia(fn (Assert $p) => $p->where('expenses.total', 0));
        $this->put(self::URL.'/'.$other->id, $this->input())->assertNotFound();
        $this->delete(self::URL.'/'.$other->id)->assertNotFound();
        $this->post(self::URL.'/'.$other->id.'/restore')->assertNotFound();
        $this->post(self::URL, $this->input(['branch_id' => $this->second]))->assertForbidden();
        $this->put(self::URL.'/'.$mine->id, $this->input(['branch_id' => $this->second]))->assertForbidden();
    }

    public function test_listing_and_demo_seeder(): void
    {
        $this->seed(ExpenseSeeder::class);
        $this->seed(ExpenseSeeder::class);
        $this->assertDatabaseCount('expenses', 1);
        foreach (range(1, 20) as $n) {
            $this->expense(['title' => sprintf('Rent %02d', $n)]);
        }
        $this->get(self::URL.'?sort=title&dir=asc')->assertInertia(fn (Assert $p) => $p->component('clinic/expenses/index')
            ->where('expenses.total', 21)->has('expenses.data', 20)->where('expenses.data.0.title', 'Demo office supplies'));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $p) => $p->has('expenses.data', 1));
        foreach (['q=rent%2001' => 1, 'q=demo-001' => 1, 'q=%25' => 0, 'state=approved' => 0, 'category=999' => 0] as $q => $count) {
            $this->get(self::URL.'?'.$q)->assertInertia(fn (Assert $p) => $p->where('expenses.total', $count));
        }
    }

    public function test_database_guards(): void
    {
        $row = $this->expense();
        $this->assertCount(18, DB::select('PRAGMA table_info(expenses)'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(expenses)'));
        $target = fn () => DB::table('expenses')->where('id', $row->id);
        foreach ([
            fn () => $target()->delete(),
            fn () => $target()->update(['status' => 'paid', 'approved_by' => $this->actor->id]),
            fn () => $target()->update(['status' => 'approved']),
            fn () => $target()->update(['expense_date' => '2026-02-30']),
            fn () => $target()->update(['amount' => 0]),
            fn () => $target()->update(['clinic_id' => 51]),
            fn () => $target()->update(['journal_entry_id' => 999]),
            fn () => $target()->update(['supplier_id' => 999]),
            fn () => $target()->update(['account_id' => 999]),
            fn () => $this->expense(['expense_no' => $row->expense_no]),
        ] as $write) {
            try {
                $write();
                $this->fail('Invalid expense write succeeded.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_journal_links_require_the_same_clinic_and_prevent_voiding(): void
    {
        $this->ensureClinic(51);
        $row = $this->expense();
        $url = self::URL.'/'.$row->id;
        $this->post("$url/approve")->assertSessionHasNoErrors();
        $link = fn (int $clinic) => JournalEntry::factory()->create([
            'clinic_id' => $clinic, 'legal_entity_id' => $this->legalEntity($clinic), 'created_by' => $this->actor->id,
        ])->id;
        $target = fn () => DB::table('expenses')->where('id', $row->id);
        $foreign = $link(51);
        try {
            $target()->update(['journal_entry_id' => $foreign]);
            $this->fail('Cross-clinic journal link accepted.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('FOREIGN KEY', $error->getMessage());
        }
        $target()->update(['journal_entry_id' => $link(50)]);
        $this->post("$url/void", ['reason' => 'Duplicate'])->assertSessionHasErrors('expense');
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->has('expenses.data.0.actions', 0));
    }

    public function test_audit_failure_rolls_back_the_expense_and_audit_header(): void
    {
        DB::unprepared("CREATE TRIGGER fail_expense_audit BEFORE INSERT ON audit_log_changes
            WHEN NEW.field = 'budget_check' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(self::URL, $this->input());
            $this->fail('Expense saved without audit.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Audit unavailable', $error->getMessage());
        }
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'clinic.expense_created']);
    }
}
