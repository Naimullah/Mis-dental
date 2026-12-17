<?php

namespace Tests\Feature;

use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployeeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/employees';

    private User $owner;

    private int $department;

    private int $position;

    private int $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        [$this->department, $this->position] = $this->structure(50, 'Surgery');
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
    }

    public function test_hire_change_search_and_terminate(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->employee())->assertSessionHasNoErrors();
        $id = Employee::query()->sole()->id;
        $this->post(self::URL, $this->employee())->assertSessionHasErrors('employee_no');
        $change = $this->employee(['last_name' => 'Karimi', 'status' => 'on_leave']);
        $this->put(self::URL."/{$id}", $change)->assertSessionHasErrors('employee_no');
        unset($change['employee_no']);
        $this->put(self::URL."/{$id}", $change)->assertSessionHasNoErrors();

        $this->get(self::URL.'?q=karimi&status=on_leave&type=permanent')->assertInertia(fn (Assert $page) => $page
            ->has('employees.data', 1)->where('employees.data.0.position_title', 'Surgery lead'));
        $this->get(self::URL.'?sort=status&direction=desc')->assertInertia(fn (Assert $page) => $page
            ->where('employees.data.0.status', 'on_leave'));
        $this->get('/platform/tenants/employees')->assertInertia(fn (Assert $page) => $page
            ->where('clinic', null)->where('canManage', false)->has('employees.data', 1));

        $this->put(self::URL."/{$id}", [...$change, 'status' => 'terminated'])->assertSessionHasNoErrors();
        $this->put(self::URL."/{$id}", [...$change, 'status' => 'active'])->assertSessionHasErrors('status');
        foreach (['hired', 'updated', 'terminated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.employee_'.$event, 'clinic_id' => 50]);
        }
    }

    public function test_ownership_and_user_link_rules(): void
    {
        [$otherDepartment, $otherPosition] = $this->structure(51, 'Lab');
        [, $secondPosition] = $this->structure(50, 'Reception');
        $staff = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($this->owner);

        $this->post(self::URL, $this->employee(['position_id' => $secondPosition]))->assertSessionHasErrors('position_id');
        $this->post(self::URL, $this->employee(['department_id' => $otherDepartment, 'position_id' => $otherPosition]))->assertSessionHasErrors('position_id');
        $this->post(self::URL, $this->employee(['user_id' => $this->owner->id]))->assertSessionHasErrors('user_id');
        $this->post(self::URL, $this->employee(['status' => 'terminated']))->assertSessionHasErrors('status');
        $this->post(self::URL, $this->employee(['user_id' => $staff->id]))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->employee(['employee_no' => 'E-2', 'user_id' => $staff->id]))->assertSessionHasErrors('user_id');

        // The linked account now belongs to clinic 50, so clinic 51 cannot give it a membership.
        $otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'ONE', 'name' => 'One']);
        $this->post("/platform/tenants/clinics/51/branches/{$otherBranch}/memberships",
            ['user_id' => $staff->id, 'starts_at' => '2040-01-01T00:00', 'is_primary' => false])->assertSessionHasErrors('user_id');
        $this->actingAs($staff)->delete('/settings/profile', ['password' => 'password'])->assertRedirect(route('home'));
        $this->assertFalse($staff->fresh()->is_active);
        $this->assertDatabaseHas('employees', ['user_id' => $staff->id, 'clinic_id' => 50]);
    }

    public function test_assignment_lifecycle_overlap_and_primary(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->employee())->assertSessionHasNoErrors();
        $employee = Employee::query()->sole()->id;
        $url = self::URL."/{$employee}/assignments";
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'TWO', 'name' => 'Two']);
        $input = ['branch_id' => $this->branch, 'position_id' => $this->position, 'starts_on' => '2030-01-01', 'ends_on' => null, 'is_primary' => true];

        $this->post($url, $input)->assertSessionHasNoErrors();
        $id = DB::table('employee_branch_assignments')->value('id');
        $this->post($url, [...$input, 'is_primary' => false, 'starts_on' => '2031-01-01'])->assertSessionHasErrors('starts_on');
        $this->post($url, [...$input, 'branch_id' => $second])->assertSessionHasErrors('is_primary');
        $this->post($url, [...$input, 'branch_id' => $second, 'is_primary' => false])->assertSessionHasNoErrors();

        // An open assignment blocks termination.
        $terminate = $this->employee(['status' => 'terminated']);
        unset($terminate['employee_no']);
        $this->put(self::URL."/{$employee}", $terminate)->assertSessionHasErrors('status');

        $this->patch("{$url}/{$id}/end", ['ends_on' => '2029-12-31'])->assertSessionHasErrors('ends_on');
        $this->patch("{$url}/{$id}/end", ['ends_on' => '2030-06-30'])->assertSessionHasNoErrors();
        $this->patch("{$url}/{$id}/cancel")->assertSessionHasErrors('status');
        // The end date is included, so the next period starts the day after.
        $this->post($url, [...$input, 'starts_on' => '2030-06-30'])->assertSessionHasErrors('starts_on');
        $this->post($url, [...$input, 'starts_on' => '2030-07-01'])->assertSessionHasNoErrors();
        foreach (DB::table('employee_branch_assignments')->where('status', 'active')->pluck('id') as $open) {
            $this->patch("{$url}/{$open}/cancel")->assertSessionHasNoErrors();
        }
        $this->put(self::URL."/{$employee}", $terminate)->assertSessionHasNoErrors();
        $this->post($url, [...$input, 'starts_on' => '2032-01-01'])->assertSessionHasErrors('branch_id');

        $this->get($url.'?status=ended')->assertInertia(fn (Assert $page) => $page->has('assignments.data', 1));
        $this->get('/platform/tenants/employee-assignments?q=one')->assertInertia(fn (Assert $page) => $page->has('assignments.data', 2));
        $this->get(str_replace('clinics/50', 'clinics/51', $url))->assertNotFound();
    }

    public function test_permissions_and_closed_clinic(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'hr_viewer', 'name' => 'HR viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_EMPLOYEES)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);

        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, $this->employee())->assertForbidden();
        $this->get('/platform/tenants/employee-assignments')->assertForbidden();

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->actingAs($this->owner)->post(self::URL, $this->employee())->assertSessionHasErrors('employee_no');
    }

    public function test_database_guards_history_and_ownership(): void
    {
        $row = ['clinic_id' => 50, 'employee_no' => 'E-1', 'department_id' => $this->department, 'position_id' => $this->position,
            'first_name' => 'A', 'last_name' => 'B', 'hire_date' => '2030-01-01', 'employment_type' => 'permanent', 'status' => 'active'];
        $id = DB::table('employees')->insertGetId($row);
        $assignment = ['clinic_id' => 50, 'employee_id' => $id, 'branch_id' => $this->branch, 'position_id' => $this->position,
            'starts_on' => '2030-01-01', 'is_primary' => true, 'status' => 'active'];
        DB::table('employee_branch_assignments')->insert($assignment);
        [, $foreignPosition] = $this->structure(51, 'Lab');

        $invalid = [
            fn () => DB::table('employees')->insert([...$row, 'employee_no' => 'E-2', 'position_id' => $foreignPosition]),
            fn () => DB::table('employees')->insert([...$row, 'employee_no' => 'E-3', 'user_id' => $this->owner->id]),
            fn () => DB::table('employees')->where('id', $id)->update(['employee_no' => 'X']),
            fn () => DB::table('employees')->delete(),
            fn () => DB::table('employee_branch_assignments')->insert([...$assignment, 'is_primary' => false]),
            fn () => DB::table('employee_branch_assignments')->update(['starts_on' => '2029-01-01']),
            fn () => DB::table('employee_branch_assignments')->delete(),
        ];
        foreach ($invalid as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('employees', 1);
                $this->assertDatabaseCount('employee_branch_assignments', 1);
            }
        }
    }

    /** @return array{int, int} department and position ids */
    private function structure(int $clinic, string $name): array
    {
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => $name]);

        return [$department, DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => $name.' lead'])];
    }

    /** @param array<string, mixed> $override */
    private function employee(array $override = []): array
    {
        return [...['employee_no' => 'E-1', 'first_name' => 'Zahra', 'last_name' => 'Ahmadi', 'department_id' => $this->department,
            'position_id' => $this->position, 'user_id' => null, 'hire_date' => '2030-01-01', 'employment_type' => 'permanent',
            'status' => 'active'], ...$override];
    }
}
