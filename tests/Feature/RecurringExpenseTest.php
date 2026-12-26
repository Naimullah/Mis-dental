<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\RecurringExpense;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\RecurringExpenseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class RecurringExpenseTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/recurring-expenses';

    private const CODES = ['clinic.recurring_expenses.view', 'clinic.recurring_expenses.create', 'clinic.recurring_expenses.update'];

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
        $role = DB::table('roles')->insertGetId(['code' => 'rec_'.$user->id, 'name' => 'Recurring '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->actor->id]);
        $this->grant('rec_'.$user->id, ...$codes);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + [
            'branch_id' => $this->branch, 'category_id' => $this->category, 'title' => 'Building rent', 'expected_amount' => '60000.125',
            'currency_code' => 'AFN', 'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'next_due_on' => '2026-02-01', 'is_active' => true,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function template(array $overrides = []): RecurringExpense
    {
        return RecurringExpense::factory()->create($overrides + ['clinic_id' => 50, 'branch_id' => $this->branch, 'category_id' => $this->category]);
    }

    public function test_create_and_update_round_to_the_currency_and_are_audited(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $expense = RecurringExpense::sole();
        $this->assertSame(['60000.1300', '2026-01-01', 50], [$expense->expected_amount, $expense->starts_on, (int) $expense->clinic_id]);
        $this->put(self::URL.'/'.$expense->id, $this->input(['title' => 'Office rent', 'expected_amount' => '70000', 'is_active' => false]))->assertSessionHasNoErrors();
        $this->assertFalse($expense->fresh()->is_active);
        // Saving the same values again writes nothing.
        $this->put(self::URL.'/'.$expense->id, $this->input(['title' => 'Office rent', 'expected_amount' => '70000', 'is_active' => false]))->assertSessionHasNoErrors();

        $logs = AuditLog::query()->where('entity_type', 'recurring_expense')->get();
        $this->assertEqualsCanonicalizing(['clinic.recurring_expense_created', 'clinic.recurring_expense_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'title', 'old_value' => 'Building rent', 'new_value' => 'Office rent']);
    }

    public function test_values_titles_and_links_are_validated_and_refusals_audited(): void
    {
        $this->post(self::URL, [])->assertSessionHasErrors(['category_id', 'title', 'expected_amount', 'currency_code', 'frequency', 'starts_on', 'next_due_on', 'is_active']);
        foreach ([['expected_amount' => '-1'], ['expected_amount' => '1e3'], ['expected_amount' => '0.001'], ['frequency' => 'daily'], ['starts_on' => '2026-02-30'], ['clinic_id' => 51]] as $bad) {
            $this->post(self::URL, $this->input($bad))->assertSessionHasErrors(array_key_first($bad));
        }
        $this->post(self::URL, $this->input(['next_due_on' => '2025-12-31']))->assertSessionHasErrors('next_due_on');
        DB::table('currencies')->insertOrIgnore(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => false]);
        $this->post(self::URL, $this->input(['currency_code' => 'USD']))->assertSessionHasErrors('currency_code');

        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['title' => ' BUILDING RENT ']))->assertSessionHasErrors('title');
        // The same title is fine in another branch or for the whole clinic.
        $this->post(self::URL, $this->input(['branch_id' => $this->second]))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['branch_id' => null]))->assertSessionHasNoErrors();
        $this->assertGreaterThan(0, AuditLog::query()->where('action', 'clinic.recurring_expense_create_refused')->where('result', 'failure')->count());

        DB::table('expense_categories')->where('id', $this->category)->update(['is_active' => false]);
        $this->post(self::URL, $this->input(['title' => 'New']))->assertSessionHasErrors('category_id');
        // A template keeps the category that was deactivated later.
        $first = RecurringExpense::query()->orderBy('id')->firstOrFail();
        $this->put(self::URL.'/'.$first->id, $this->input(['title' => 'Renamed']))->assertSessionHasNoErrors();
    }

    public function test_archive_and_restore_with_conflict_checks(): void
    {
        $expense = $this->template(['title' => 'Internet']);
        $url = self::URL.'/'.$expense->id;
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($expense);
        $this->delete($url)->assertSessionHasErrors('expense');
        $this->put($url, $this->input())->assertSessionHasErrors('expense');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0));
        $this->get(self::URL.'?state=archived')->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1)->where('expenses.data.0.archived', true));

        $other = $this->template(['title' => 'internet']);
        $this->post("$url/restore")->assertSessionHasErrors('title');
        $other->delete();
        DB::table('expense_categories')->where('id', $this->category)->update(['is_active' => false]);
        $this->post("$url/restore")->assertSessionHasErrors('category_id');
        DB::table('expense_categories')->where('id', $this->category)->update(['is_active' => true]);
        $this->post("$url/restore")->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($expense);
        $this->post("$url/restore")->assertSessionHasErrors('expense');
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.recurring_expense_restored']);
    }

    public function test_a_branch_user_sees_and_changes_only_that_branch(): void
    {
        $mine = $this->template(['title' => 'Mine']);
        $theirs = $this->template(['title' => 'Theirs', 'branch_id' => $this->second]);
        $clinicWide = $this->template(['title' => 'Everywhere', 'branch_id' => null]);
        $this->actingAs($this->branchUser($this->branch, ...self::CODES));

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1)->where('expenses.data.0.title', 'Mine')
            ->where('expenses.data.0.can_update', true)->has('branches', 1)->where('access.viewClinic', false));
        $this->get(self::URL.'?branch='.$this->second)->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0));
        $this->get(self::URL.'?branch=clinic')->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0));
        foreach ([$theirs, $clinicWide] as $foreign) {
            $this->put(self::URL.'/'.$foreign->id, $this->input())->assertForbidden();
            $this->delete(self::URL.'/'.$foreign->id)->assertForbidden();
            $this->post(self::URL.'/'.$foreign->id.'/restore')->assertForbidden();
        }
        $this->post(self::URL, $this->input(['branch_id' => $this->second]))->assertForbidden();
        $this->post(self::URL, $this->input(['branch_id' => null]))->assertForbidden();
        $this->put(self::URL.'/'.$mine->id, $this->input(['branch_id' => $this->second]))->assertForbidden();
        $this->put(self::URL.'/'.$mine->id, $this->input(['branch_id' => null]))->assertForbidden();
        $this->post(self::URL, $this->input(['title' => 'Water']))->assertSessionHasNoErrors();
    }

    public function test_permissions_default_to_deny(): void
    {
        $expense = $this->template();
        $nobody = $this->branchUser($this->branch);
        $this->actingAs($nobody)->get(self::URL)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('expenses'));
        $this->post(self::URL, $this->input())->assertForbidden();
        $viewer = $this->branchUser($this->branch, self::CODES[0]);
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.data.0.can_update', false)->has('access.create', 0));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL.'/'.$expense->id, $this->input())->assertForbidden();
        $this->delete(self::URL.'/'.$expense->id)->assertForbidden();
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $foreignBranch = $this->branch(51, 'OTHER');
        $foreignCategory = $this->category(51, 'RENT');
        $foreign = $this->template(['clinic_id' => 51, 'branch_id' => $foreignBranch, 'category_id' => $foreignCategory]);

        $this->post(self::URL, $this->input(['branch_id' => $foreignBranch]))->assertSessionHasErrors('branch_id');
        $this->post(self::URL, $this->input(['category_id' => $foreignCategory]))->assertSessionHasErrors('category_id');
        $this->put(self::URL.'/'.$foreign->id, $this->input())->assertNotFound();
        $this->delete(self::URL.'/'.$foreign->id)->assertNotFound();
        $this->post(self::URL.'/'.$foreign->id.'/restore')->assertNotFound();
        $this->get('/clinic/51/recurring-expenses')->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0)->has('categories', 1));
        $this->assertNotSoftDeleted($foreign);
    }

    public function test_list_search_filter_sort_pagination_and_translated_category(): void
    {
        foreach (range(1, 20) as $number) {
            $this->template(['title' => sprintf('Item %02d', $number), 'next_due_on' => sprintf('2026-03-%02d', $number)]);
        }
        $this->template(['title' => 'Zed 100%', 'frequency' => 'yearly', 'next_due_on' => '2026-02-01', 'is_active' => false]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/recurring-expenses/index')
            ->where('expenses.total', 21)->has('expenses.data', 20)->where('expenses.data.0.title', 'Zed 100%'));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1));
        $this->get(self::URL.'?sort=title&dir=asc')->assertInertia(fn (Assert $page) => $page->where('expenses.data.0.title', 'Item 01'));
        $this->get(self::URL.'?q=item%2007')->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1));
        $this->get(self::URL.'?frequency=yearly&state=paused')->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1));
        $this->get(self::URL.'?category=999')->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0));

        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        DB::table('expense_category_translations')->insert(['clinic_id' => 50, 'category_id' => $this->category, 'locale_code' => 'en', 'display_name' => 'Rent (translated)']);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('categories.0.name', 'Rent (translated)'));
    }

    public function test_database_guards_reject_invalid_rows(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(recurring_expenses)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'category_id', 'title', 'expected_amount', 'currency_code', 'frequency',
            'starts_on', 'next_due_on', 'is_active', 'deleted_at'], $columns);
        $id = $this->template(['title' => 'Rent'])->id;
        $row = (array) DB::table('recurring_expenses')->where('id', $id)->first();
        unset($row['id']);
        $new = ['title' => 'Other'] + $row;
        $table = fn () => DB::table('recurring_expenses')->where('id', $id);
        foreach ([
            fn () => DB::table('recurring_expenses')->insert(['title' => 'RENT'] + $row),
            fn () => DB::table('recurring_expenses')->insertOrIgnore(['id' => $id] + $new),
            fn () => DB::table('recurring_expenses')->insert(['expected_amount' => 0] + $new),
            fn () => DB::table('recurring_expenses')->insert(['frequency' => 'daily'] + $new),
            fn () => DB::table('recurring_expenses')->insert(['next_due_on' => '2025-01-01'] + $new),
            fn () => DB::table('recurring_expenses')->insert(['starts_on' => '2026-02-30'] + $new),
            fn () => DB::table('recurring_expenses')->insert(['category_id' => 999999] + $new),
            fn () => $table()->update(['clinic_id' => 51]),
            fn () => $table()->delete(),
        ] as $write) {
            try {
                $write();
                $this->fail('The database accepted an invalid recurring expense write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('recurring_expenses', 1);
            }
        }
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(RecurringExpenseSeeder::class);
        $this->seed(RecurringExpenseSeeder::class);
        $this->assertDatabaseCount('recurring_expenses', 1);
    }
}
