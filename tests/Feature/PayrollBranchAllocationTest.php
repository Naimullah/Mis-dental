<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\PayrollBranchAllocation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\PayrollShares;
use Database\Seeders\Finance\PayrollBranchAllocationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PayrollBranchAllocationTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/payroll-allocations';

    private const CODES = ['clinic.payrolls.view', 'clinic.payrolls.view_sensitive', 'clinic.payroll_branch_allocations.view',
        'clinic.payroll_branch_allocations.create', 'clinic.payroll_branch_allocations.update'];

    private User $actor;

    private int $branch;

    private int $second;

    private int $entity;

    private int $payroll;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant('clinic_admin', ...self::CODES);
        $this->actingAs($this->actor);
        $main = DB::table('clinic_branches')->where('clinic_id', 50)->first();
        $this->branch = (int) $main->id;
        $this->entity = (int) $main->legal_entity_id;
        $this->second = $this->branch(50, 'TWO', $this->entity);
        // A split across two branches needs the administrator to work in both.
        $this->member($this->actor, $this->second, 'clinic_admin');
        $this->payroll = $this->payroll(50, 'E-1', [$this->branch, $this->second], $this->entity);
    }

    private function grant(string $role, string ...$codes): void
    {
        $id = DB::table('roles')->where(['scope' => 'clinic', 'code' => $role])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function branch(int $clinic, string $code, int $entity): int
    {
        return DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
    }

    private function member(User $user, int $branch, string $roleCode): void
    {
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'assigned_by' => $this->actor->id,
            'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => $roleCode])->value('id')]);
    }

    /** @param list<int> $branches */
    private function payroll(int $clinic, string $number, array $branches, int $entity): int
    {
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dept '.$number]);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead '.$number]);
        $employee = DB::table('employees')->insertGetId([
            'clinic_id' => $clinic, 'employee_no' => $number, 'first_name' => 'Test', 'last_name' => 'Person '.$number,
            'department_id' => $department, 'position_id' => $position, 'hire_date' => '2025-01-01', 'employment_type' => 'permanent', 'status' => 'active',
        ]);
        foreach ($branches as $index => $branch) {
            DB::table('employee_branch_assignments')->insert(['clinic_id' => $clinic, 'employee_id' => $employee, 'branch_id' => $branch,
                'position_id' => $position, 'starts_on' => '2025-01-01', 'is_primary' => $index === 0, 'status' => 'active']);
        }
        $period = DB::table('payroll_periods')->where('clinic_id', $clinic)->value('id');
        if ($period === null) {
            $period = DB::table('payroll_periods')->insertGetId([
                'clinic_id' => $clinic, 'legal_entity_id' => $entity, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'payment_due_on' => '2026-02-05',
            ]);
            DB::table('payroll_periods')->where('id', $period)->update(['status' => 'processing']);
        }

        return DB::table('payrolls')->insertGetId([
            'clinic_id' => $clinic, 'period_id' => $period, 'employee_id' => $employee, 'currency_code' => 'AFN',
            'gross_snapshot' => 1000.01, 'deduction_snapshot' => 0, 'net_snapshot' => 1000.01, 'prepared_by' => $this->actor->id,
        ]);
    }

    /** A clinic administrator whose second membership, at one branch, carries only the given codes. */
    private function adminWithout(int $branch, string ...$codes): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        $admin = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        $role = DB::table('roles')->insertGetId(['code' => 'alloc_'.$user->id, 'name' => 'Allocations '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->actor->id]);
        $this->grant('alloc_'.$user->id, ...$codes);
        // Administrator at a branch without a legal entity, so that role adds no branch permission to this one.
        $other = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'HQ'.$user->id, 'name' => 'HQ', 'status' => 'closed', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en',
        ]);
        $adminMembership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $other, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('user_branch_roles')->insert(['membership_id' => $adminMembership, 'role_id' => $admin, 'assigned_by' => $this->actor->id]);

        return $user;
    }

    /**
     * @param  array<int, string>  $shares
     * @return array{shares: list<array{branch_id: int, share_percent: string}>}
     */
    private function input(array $shares): array
    {
        $rows = [];
        foreach ($shares as $branch => $percent) {
            $rows[] = ['branch_id' => $branch, 'share_percent' => $percent];
        }

        return ['shares' => $rows];
    }

    private function url(?int $payroll = null): string
    {
        return self::URL.'/'.($payroll ?? $this->payroll);
    }

    public function test_create_change_and_clear_are_audited_without_amounts(): void
    {
        $this->put($this->url(), $this->input([$this->branch => '60', $this->second => '40']))->assertSessionHasNoErrors();
        $this->assertSame(['60.00000', '40.00000'], PayrollBranchAllocation::query()->orderBy('branch_id')->pluck('share_percent')->all());
        $this->put($this->url(), $this->input([$this->branch => '33.33333', $this->second => '66.66667']))->assertSessionHasNoErrors();
        // Saving the same split again writes nothing.
        $this->put($this->url(), $this->input([$this->second => '66.66667', $this->branch => '33.33333']))->assertSessionHasNoErrors();
        $this->delete($this->url())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payroll_branch_allocations', 0);

        $logs = AuditLog::query()->where('action', 'like', 'clinic.payroll_branch_allocation_%')->get();
        $this->assertEqualsCanonicalizing(['clinic.payroll_branch_allocation_created', 'clinic.payroll_branch_allocation_updated',
            'clinic.payroll_branch_allocation_cleared'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'branch_'.$this->branch, 'old_value' => '60.00000', 'new_value' => '33.33333']);
        $this->assertDatabaseMissing('audit_log_changes', ['new_value' => '1000.01']);
    }

    public function test_the_shares_are_validated_and_refusals_audited(): void
    {
        foreach ([[$this->branch => '99.99999'], [$this->branch => '60', $this->second => '40.00001'], [$this->branch => '100', $this->second => '0']] as $bad) {
            $this->put($this->url(), $this->input($bad))->assertSessionHasErrors('shares');
        }
        $this->put($this->url(), [])->assertSessionHasErrors('shares');
        $this->put($this->url(), $this->input([$this->branch => '-1']))->assertSessionHasErrors('shares.0.share_percent');
        $this->put($this->url(), $this->input([$this->branch => '1.000001']))->assertSessionHasErrors('shares.0.share_percent');
        $this->put($this->url(), ['shares' => [['branch_id' => $this->branch, 'share_percent' => '50'], ['branch_id' => $this->branch, 'share_percent' => '50']]])
            ->assertSessionHasErrors('shares.0.branch_id');
        // A branch of the same legal entity where the employee is not assigned.
        $unassigned = $this->branch(50, 'THREE', $this->entity);
        $this->member($this->actor, $unassigned, 'clinic_admin');
        $this->put($this->url(), $this->input([$unassigned => '100']))->assertSessionHasErrors('shares');
        $this->assertDatabaseCount('payroll_branch_allocations', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.payroll_branch_allocation_refused', 'result' => 'failure']);
    }

    public function test_the_split_is_frozen_after_draft_and_approval_needs_a_complete_or_no_split(): void
    {
        $this->put($this->url(), $this->input([$this->branch => '100']))->assertSessionHasNoErrors();
        DB::table('payrolls')->where('id', $this->payroll)->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);
        $this->put($this->url(), $this->input([$this->second => '100']))->assertSessionHasErrors('allocation');
        $this->delete($this->url())->assertSessionHasErrors('allocation');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.data.0.can_edit', false)->where('payrolls.data.0.shares.0.share_percent', '100'));

        $unsplit = $this->payroll(50, 'E-2', [$this->branch], $this->entity);
        $partial = $this->payroll(50, 'E-3', [$this->branch], $this->entity);
        DB::table('payroll_branch_allocations')->insert(['clinic_id' => 50, 'payroll_id' => $partial, 'branch_id' => $this->branch, 'share_percent' => 60]);
        $approve = fn (int $id) => DB::table('payrolls')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);
        $this->assertSame(1, $approve($unsplit));
        $this->expectException(QueryException::class);
        $approve($partial);
    }

    public function test_amounts_are_split_without_loss(): void
    {
        $this->assertSame([1 => '333.34', 2 => '333.34', 3 => '333.33'], PayrollShares::split('1000.01', 2, [1 => '33.33333', 2 => '33.33334', 3 => '33.33333']));
        $this->assertSame([1 => '1', 2 => '0'], PayrollShares::split('1', 0, [1 => '50', 2 => '50']));
        $this->put($this->url(), $this->input([$this->branch => '50', $this->second => '50']))->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.data.0.gross', '1000.01')
            ->where('payrolls.data.0.shares.0.gross', '500.01')->where('payrolls.data.0.shares.1.gross', '500.00'));
    }

    public function test_a_user_without_a_branch_sees_and_changes_nothing_of_it(): void
    {
        $this->put($this->url(), $this->input([$this->branch => '60', $this->second => '40']))->assertSessionHasNoErrors();
        $mine = $this->payroll(50, 'E-2', [$this->branch, $this->second], $this->entity);
        $this->actingAs($this->adminWithout($this->branch, ...self::CODES));

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.data.0.id', $mine)->where('payrolls.data.0.eligible', [$this->branch])
            ->where('payrolls.data.1.hidden', 1)->has('payrolls.data.1.shares', 1)->where('payrolls.data.1.shares.0.gross', '600.01')->where('payrolls.data.1.can_edit', false));
        $this->get(self::URL.'?branch='.$this->second)->assertInertia(fn (Assert $page) => $page->where('filters.branch', 0));
        $this->put($this->url(), $this->input([$this->branch => '100']))->assertForbidden();
        $this->delete($this->url())->assertForbidden();
        $this->put($this->url($mine), $this->input([$this->second => '100']))->assertForbidden();
        $this->put($this->url($mine), $this->input([$this->branch => '100']))->assertSessionHasNoErrors();
    }

    public function test_permissions_default_to_deny(): void
    {
        $viewer = $this->adminWithout($this->branch, ...array_slice(self::CODES, 0, 3));
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.data.0.can_edit', false));
        $this->put($this->url(), $this->input([$this->branch => '100']))->assertForbidden();
        $this->delete($this->url())->assertForbidden();

        // Without sight of payroll amounts there is nothing to see here.
        $blind = $this->adminWithout($this->branch, 'clinic.payroll_branch_allocations.view');
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', 'clinic.payrolls.view_sensitive')->value('id'))
            ->where('role_id', DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id'))->delete();
        $this->actingAs($blind)->get(self::URL)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('payrolls'));
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 51, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'OTHER-51',
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = $this->branch(51, 'OTHER', $entity);
        $foreign = $this->payroll(51, 'F-1', [$branch], $entity);

        $this->put($this->url(), $this->input([$branch => '100']))->assertSessionHasErrors('shares');
        $this->put($this->url($foreign), $this->input([$branch => '100']))->assertNotFound();
        $this->delete($this->url($foreign))->assertNotFound();
        $this->get('/clinic/51/payroll-allocations')->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 1));
        $this->assertDatabaseCount('payroll_branch_allocations', 0);
    }

    public function test_list_search_filters_sort_and_pagination(): void
    {
        foreach (range(2, 21) as $number) {
            $this->payroll(50, sprintf('P-%02d', $number), [$this->branch], $this->entity);
        }
        $this->put($this->url(), $this->input([$this->second => '100']))->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/payroll-allocations/index')
            ->where('payrolls.total', 21)->has('payrolls.data', 20));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('payrolls.data', 1));
        $this->get(self::URL.'?sort=employee_no&dir=asc')->assertInertia(fn (Assert $page) => $page->where('payrolls.data.0.employee_no', 'E-1'));
        $this->get(self::URL.'?q=p-07')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 1));
        $this->get(self::URL.'?state=allocated')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 1));
        $this->get(self::URL.'?state=unallocated')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 20));
        $this->get(self::URL.'?branch='.$this->second)->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 1));
        $this->get(self::URL.'?period=999')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 0));
    }

    public function test_database_guards_reject_invalid_rows(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(payroll_branch_allocations)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'payroll_id', 'branch_id', 'share_percent'], $columns);
        $row = ['clinic_id' => 50, 'payroll_id' => $this->payroll, 'branch_id' => $this->branch, 'share_percent' => 50];
        $id = DB::table('payroll_branch_allocations')->insertGetId($row);
        $table = fn () => DB::table('payroll_branch_allocations')->where('id', $id);
        $rejected = function (callable ...$writes): void {
            foreach ($writes as $write) {
                try {
                    $write();
                    $this->fail('The database accepted an invalid allocation write.');
                } catch (QueryException) {
                    $this->assertDatabaseCount('payroll_branch_allocations', 1);
                }
            }
        };
        $second = ['branch_id' => $this->second] + $row;
        $rejected(
            fn () => DB::table('payroll_branch_allocations')->insert($row),
            fn () => DB::table('payroll_branch_allocations')->insertOrIgnore(['id' => $id] + $second),
            fn () => DB::table('payroll_branch_allocations')->insert(['share_percent' => 0] + $second),
            fn () => DB::table('payroll_branch_allocations')->insert(['share_percent' => 100.5] + $second),
            fn () => DB::table('payroll_branch_allocations')->insert(['branch_id' => 999999] + $row),
            fn () => $table()->update(['branch_id' => $this->second]),
        );
        DB::table('payrolls')->where('id', $this->payroll)->update(['status' => 'reversed']);
        $rejected(
            fn () => DB::table('payroll_branch_allocations')->insert($second),
            fn () => $table()->update(['share_percent' => 10]),
            fn () => $table()->delete(),
        );
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(PayrollBranchAllocationSeeder::class);
        $this->seed(PayrollBranchAllocationSeeder::class);
        $this->assertDatabaseCount('payroll_branch_allocations', 1);
    }
}
