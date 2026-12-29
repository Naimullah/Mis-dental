<?php

namespace Tests\Feature;

use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseBranchAllocation;
use App\Models\Users\User;
use Database\Seeders\Finance\ExpenseBranchAllocationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class ExpenseBranchAllocationTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/expense-allocations';

    private const CODES = ['clinic.expenses.view', 'clinic.expenses.approve', 'clinic.expenses.update', 'clinic.expense_branch_allocations.view',
        'clinic.expense_branch_allocations.create', 'clinic.expense_branch_allocations.update'];

    private User $actor;

    private Expense $expense;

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
        $this->member($this->second);
        $this->category = $this->category(50, 'RENT');
        $this->expense = $this->expense(['amount' => '100.0000', 'currency_code' => 'AFN']);
    }

    /** The administrator's role applies only at branches they are a member of. */
    private function member(int $branch): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $this->actor->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->actor->id]);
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

    /** @param array<string,mixed> $overrides */
    private function expense(array $overrides = []): Expense
    {
        return Expense::factory()->create($overrides + ['clinic_id' => 50, 'branch_id' => $this->branch, 'category_id' => $this->category, 'created_by' => $this->actor->id]);
    }

    /**
     * @param  array<int, string|int>  $shares  branch => percentage
     * @return TestResponse<Response>
     */
    private function split(array $shares, ?Expense $expense = null): TestResponse
    {
        $rows = [];
        foreach ($shares as $branch => $percent) {
            $rows[] = ['branch_id' => $branch, 'share_percent' => (string) $percent];
        }

        return $this->put(self::URL.'/'.($expense ?? $this->expense)->id, ['shares' => $rows]);
    }

    /** @return list<float> */
    private function stored(): array
    {
        return array_values(DB::table('expense_branch_allocations')->where('expense_id', $this->expense->id)->orderBy('branch_id')
            ->pluck('share_percent')->map(fn (mixed $share): float => (float) $share)->all());
    }

    /** @return TestResponse<Response> */
    private function approve(): TestResponse
    {
        return $this->post('/clinic/50/expenses/'.$this->expense->id.'/approve');
    }

    public function test_split_is_created_changed_cleared_and_audited(): void
    {
        $this->split([$this->branch => 60, $this->second => 40])->assertSessionHasNoErrors();
        $this->assertSame([60.0, 40.0], $this->stored());
        $this->split([$this->second => 100])->assertSessionHasNoErrors();
        $this->assertSame([100.0], $this->stored());
        $this->delete(self::URL.'/'.$this->expense->id)->assertSessionHasNoErrors();
        $this->assertSame([], $this->stored());
        foreach (['created', 'updated', 'cleared'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.expense_branch_allocation_'.$event]);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'branch_'.$this->branch, 'old_value' => '60.00000']);
    }

    public function test_total_and_branches_are_checked(): void
    {
        $this->split([$this->branch => 60, $this->second => 39])->assertSessionHasErrors('shares');
        $this->split([$this->branch => 100, $this->second => 0])->assertSessionHasErrors('shares');
        DB::table('clinic_branches')->where('id', $this->second)->update(['status' => 'suspended']);
        $this->split([$this->branch => 60, $this->second => 40])->assertForbidden();
        $this->assertSame([], $this->stored());
    }

    public function test_a_suspended_branch_cannot_be_silently_removed_from_a_split(): void
    {
        $this->split([$this->branch => 60, $this->second => 40])->assertSessionHasNoErrors();
        DB::table('clinic_branches')->where('id', $this->second)->update(['status' => 'suspended']);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.data.0.can_edit', false)
            ->where('expenses.data.0.hidden', 1)->has('expenses.data.0.shares', 1)->has('branches', 1));
        $this->split([$this->branch => 100])->assertForbidden();
        $this->delete(self::URL.'/'.$this->expense->id)->assertForbidden();
        $this->assertSame([60.0, 40.0], $this->stored());
        DB::table('clinic_branches')->where('id', $this->second)->update(['status' => 'active']);
        $this->split([$this->branch => 100])->assertSessionHasNoErrors();
        $this->approve()->assertSessionHasNoErrors();
    }

    public function test_approval_freezes_the_split(): void
    {
        $this->split([$this->branch => 60, $this->second => 40])->assertSessionHasNoErrors();
        DB::table('clinic_branches')->where('id', $this->second)->update(['status' => 'suspended']);
        $this->approve()->assertSessionHasErrors('expense');
        $this->assertSame('recorded', $this->expense->refresh()->status->value);
        DB::table('clinic_branches')->where('id', $this->second)->update(['status' => 'active']);
        $this->approve()->assertSessionHasNoErrors();
        $this->split([$this->branch => 100])->assertSessionHasErrors('allocation');
        $this->delete(self::URL.'/'.$this->expense->id)->assertSessionHasErrors('allocation');
        $this->assertSame([60.0, 40.0], $this->stored());
    }

    public function test_rejected_and_void_expenses_preserve_their_allocations(): void
    {
        $this->grant('clinic_admin', 'clinic.expenses.void');
        foreach (['reject', 'void'] as $action) {
            $expense = $this->expense();
            $this->split([$this->branch => 100], $expense)->assertSessionHasNoErrors();
            $this->post('/clinic/50/expenses/'.$expense->id.'/'.$action, ['reason' => 'Duplicate expense'])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->split([$this->second => 100], $expense)->assertSessionHasErrors('allocation');
            $this->delete(self::URL.'/'.$expense->id)->assertSessionHasErrors('allocation');
            $this->assertDatabaseHas('expense_branch_allocations', [
                'clinic_id' => 50, 'expense_id' => $expense->id, 'branch_id' => $this->branch, 'share_percent' => 100,
            ]);
        }
    }

    public function test_a_split_does_not_block_archive_and_restore(): void
    {
        $this->split([$this->branch => 100])->assertSessionHasNoErrors();
        $url = '/clinic/50/expenses/'.$this->expense->id;
        $this->delete($url)->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('expenses.data.0.archived', true)->where('expenses.data.0.can_edit', false)
            ->where('expenses.data.0.shares.0.share_percent', '100'));
        $this->split([$this->second => 100])->assertNotFound();
        $this->delete(self::URL.'/'.$this->expense->id)->assertNotFound();
        $this->post("$url/restore")->assertSessionHasNoErrors();
        $this->assertSame([100.0], $this->stored());
    }

    public function test_database_guards(): void
    {
        $this->split([$this->branch => 60, $this->second => 40])->assertSessionHasNoErrors();
        $rows = fn () => DB::table('expense_branch_allocations')->where('expense_id', $this->expense->id);
        $row = (array) $rows()->first();
        $other = $this->expense(['currency_code' => 'AFN']);
        $this->ensureClinic(51);
        $foreign = $this->branch(51, 'OTHER');
        $writes = [
            fn () => $rows()->update(['expense_id' => $other->id]),
            fn () => DB::statement('INSERT OR REPLACE INTO expense_branch_allocations SELECT * FROM expense_branch_allocations WHERE id = '.$row['id']),
            fn () => DB::table('expense_branch_allocations')->insert(['clinic_id' => 50, 'expense_id' => $other->id, 'branch_id' => $foreign, 'share_percent' => '100']),
            function () use ($rows): void {
                $rows()->where('branch_id', $this->second)->update(['share_percent' => '30']);
                DB::table('expenses')->where('id', $this->expense->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id]);
            },
        ];
        foreach ($writes as $index => $write) {
            try {
                $write();
                $this->fail('Write '.$index.' was accepted.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $rows()->where('branch_id', $this->second)->update(['share_percent' => '40']);
        $this->approve()->assertSessionHasNoErrors();
        foreach ([fn () => $rows()->delete(), fn () => $rows()->update(['share_percent' => '1'])] as $write) {
            try {
                $write();
                $this->fail('A frozen split was changed.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_access_is_by_branch_clinic_and_permission(): void
    {
        $viewer = $this->branchUser($this->branch, 'clinic.expenses.view', 'clinic.expense_branch_allocations.view');
        $this->actingAs($viewer)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('expenses.data.0.can_edit', false));
        $this->split([$this->branch => 100])->assertForbidden();

        $one = $this->branchUser($this->branch, ...self::CODES);
        $this->actingAs($one);
        $this->split([$this->branch => 60, $this->second => 40])->assertForbidden();
        $this->split([$this->branch => 100])->assertSessionHasNoErrors();

        $elsewhere = $this->branchUser($this->second, ...self::CODES);
        $this->actingAs($elsewhere)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.total', 0));
        $this->split([$this->second => 100])->assertNotFound();

        // A share at a branch the reader cannot see is counted but not shown.
        $this->actingAs($this->actor);
        $this->split([$this->branch => 60, $this->second => 40])->assertSessionHasNoErrors();
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('expenses.data.0.hidden', 1)->where('expenses.data.0.shares.0.amount', '60.00')->has('expenses.data.0.shares', 1));

        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->actingAs($this->actor)->get('/clinic/51/expense-allocations')->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
    }

    public function test_foreign_expense_and_branch_are_inaccessible_and_unchanged(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $foreign = $this->branch(51, 'OTHER');
        $expense = $this->expense(['clinic_id' => 51, 'branch_id' => $foreign, 'category_id' => $this->category(51, 'OTHER')]);
        $row = ExpenseBranchAllocation::factory()->create(['clinic_id' => 51, 'expense_id' => $expense->id, 'branch_id' => $foreign]);

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1)
            ->where('expenses.data.0.id', $this->expense->id)->has('branches', 2));
        $this->split([$foreign => 100])->assertForbidden();
        $this->split([$this->branch => 100], $expense)->assertNotFound();
        $this->delete(self::URL.'/'.$expense->id)->assertNotFound();
        $this->put('/clinic/51/expense-allocations/'.$expense->id, ['shares' => [
            ['branch_id' => $foreign, 'share_percent' => '100'],
        ]])->assertForbidden();
        $this->delete('/clinic/51/expense-allocations/'.$expense->id)->assertForbidden();
        $this->assertSame('100.00000', $row->refresh()->share_percent);
        $this->assertSame([], $this->stored());
    }

    public function test_a_write_grant_without_allocation_view_is_denied(): void
    {
        $user = $this->branchUser($this->branch, 'clinic.expenses.view', 'clinic.expense_branch_allocations.create');
        $this->actingAs($user)->get(self::URL)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
        $this->split([$this->branch => 100])->assertForbidden();
    }

    public function test_duplicate_and_overprecision_inputs_cannot_replace_the_split(): void
    {
        $this->split([$this->branch => 100])->assertSessionHasNoErrors();
        $this->put(self::URL.'/'.$this->expense->id, ['shares' => [
            ['branch_id' => $this->branch, 'share_percent' => '50'],
            ['branch_id' => $this->branch, 'share_percent' => '50'],
        ]])->assertSessionHasErrors('shares.0.branch_id');
        $this->split([$this->second => '100.000000'])->assertSessionHasErrors('shares.0.share_percent');
        $this->assertSame([100.0], $this->stored());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'clinic.expense_branch_allocation_updated']);
    }

    public function test_sorted_search_keeps_filters_on_page_two(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->expense(['expense_no' => sprintf('PAGE-%02d', $i), 'title' => 'Pagination fixture']);
        }
        $this->get(self::URL.'?q=Pagination&state=unallocated&sort=expense_no&dir=asc&page=2')
            ->assertInertia(fn (Assert $page) => $page->where('expenses.total', 21)->where('expenses.current_page', 2)
                ->has('expenses.data', 1)->where('expenses.data.0.expense_no', 'PAGE-21')
                ->where('expenses.prev_page_url', fn (string $url) => str_contains($url, 'q=Pagination') && str_contains($url, 'state=unallocated')));
    }

    public function test_rounding_listing_and_filters(): void
    {
        $third = $this->branch(50, 'THREE');
        $this->member($third);
        $this->split([$this->branch => '33.33333', $this->second => '33.33333', $third => '33.33334'])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(function (Assert $page): void {
            $page->component('clinic/expense-allocations/index');
            $amounts = array_column($page->toArray()['props']['expenses']['data'][0]['shares'], 'amount');
            $this->assertEqualsWithDelta(100, array_sum($amounts), 0.000001);
        });
        foreach (['q='.$this->expense->expense_no => 1, 'q=nobody' => 0, 'state=allocated' => 1, 'state=unallocated' => 0,
            'branch='.$third => 1, 'sort=expense_no&dir=asc' => 1] as $query => $total) {
            $this->get(self::URL.'?'.$query)->assertInertia(fn (Assert $page) => $page->where('expenses.total', $total));
        }
    }

    public function test_seeder_puts_each_recorded_expense_on_its_branch_once(): void
    {
        $this->seed(ExpenseBranchAllocationSeeder::class);
        $this->seed(ExpenseBranchAllocationSeeder::class);
        $this->assertSame([100.0], $this->stored());
    }
}
