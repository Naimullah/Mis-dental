<?php

namespace Tests\Feature;

use App\Enums\EmployeeAssignmentStatus;
use App\Models\Audit\AuditLog;
use App\Models\Employees\EmployeeBranchAssignment;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Table 108, sheet step 6. Access is the flat platform-wide permission (owner's Step 2 decision), so "a user
 * without that branch" is a user without the permission.
 */
class EmployeeAssignmentAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    /** @var array<int, array{employee: int, branch: int, position: int}> */
    private array $clinics = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        foreach ([50, 51] as $clinic) {
            $this->ensureClinic($clinic);
            $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Surgery']);
            $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead']);
            $this->clinics[$clinic] = [
                'position' => $position,
                'branch' => DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'ONE', 'name' => 'One']),
                'employee' => DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => 'E-1', 'department_id' => $department,
                    'position_id' => $position, 'first_name' => 'Zahra', 'last_name' => 'Ahmadi', 'hire_date' => '2030-01-01',
                    'employment_type' => 'permanent', 'status' => 'active']),
            ];
        }
    }

    private function url(int $clinic, ?int $employee = null): string
    {
        return "/platform/tenants/clinics/{$clinic}/employees/".($employee ?? $this->clinics[$clinic]['employee']).'/assignments';
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return ['branch_id' => $this->clinics[50]['branch'], 'position_id' => $this->clinics[50]['position'],
            'starts_on' => '2030-01-01', 'ends_on' => null, 'is_primary' => true, ...$override];
    }

    private function create(): EmployeeBranchAssignment
    {
        $this->actingAs($this->owner)->post($this->url(50), $this->input())->assertSessionHasNoErrors();

        return EmployeeBranchAssignment::query()->sole();
    }

    public function test_a_valid_create_and_update_succeed_and_are_audited_by_the_signed_actor(): void
    {
        $assignment = $this->create();
        $this->put($this->url(50).'/'.$assignment->id, ['position_id' => $this->clinics[50]['position'], 'ends_on' => '2030-12-31', 'is_primary' => false])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_branch_assignments', ['id' => $assignment->id, 'ends_on' => '2030-12-31', 'is_primary' => false]);

        $logs = AuditLog::where('entity_type', 'employee_assignment')->get();
        $this->assertEqualsCanonicalizing(['clinic.assignment_created', 'clinic.assignment_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_another_clinics_employee_branch_or_position_cannot_be_linked(): void
    {
        $this->actingAs($this->owner);
        $this->post($this->url(50), $this->input(['branch_id' => $this->clinics[51]['branch']]))->assertSessionHasErrors('branch_id');
        $this->post($this->url(50), $this->input(['position_id' => $this->clinics[51]['position']]))->assertSessionHasErrors('position_id');
        $this->post($this->url(50, $this->clinics[51]['employee']), $this->input())->assertNotFound();
        $this->post($this->url(50), $this->input(['clinic_id' => 51, 'employee_id' => 1, 'status' => 'ended']))
            ->assertSessionHasErrors(['clinic_id', 'employee_id', 'status']);
        $this->assertDatabaseCount('employee_branch_assignments', 0);
    }

    public function test_invalid_state_changes_are_rejected(): void
    {
        $assignment = $this->create();
        $url = $this->url(50).'/'.$assignment->id;
        $this->patch($url.'/end', ['ends_on' => '2030-06-30'])->assertSessionHasNoErrors();

        $this->patch($url.'/cancel')->assertSessionHasErrors('status');
        $this->patch($url.'/end', ['ends_on' => '2030-07-31'])->assertSessionHasErrors('status');
        $this->put($url, ['position_id' => $this->clinics[50]['position'], 'ends_on' => null, 'is_primary' => true])->assertSessionHasErrors('status');
        $this->assertSame(EmployeeAssignmentStatus::Ended, $assignment->refresh()->status);
        $this->assertSame('2030-06-30', substr((string) $assignment->ends_on, 0, 10));
        foreach (EmployeeAssignmentStatus::cases() as $from) {
            foreach (EmployeeAssignmentStatus::cases() as $to) {
                $this->assertSame($from === EmployeeAssignmentStatus::Active && $to !== $from, $from->canBecome($to));
            }
        }
    }

    public function test_another_clinic_cannot_read_or_change_the_rows(): void
    {
        $assignment = $this->create();
        foreach ([$this->url(51, $this->clinics[50]['employee']), $this->url(51)] as $url) {
            $this->put("{$url}/{$assignment->id}", ['position_id' => $this->clinics[51]['position'], 'is_primary' => false])->assertNotFound();
            $this->patch("{$url}/{$assignment->id}/end", ['ends_on' => '2030-06-30'])->assertNotFound();
            $this->patch("{$url}/{$assignment->id}/cancel")->assertNotFound();
        }
        $this->get($this->url(51, $this->clinics[50]['employee']))->assertNotFound();
        $this->get($this->url(51))->assertInertia(fn (Assert $page) => $page->has('assignments.data', 0));
        $this->assertSame(EmployeeAssignmentStatus::Active, $assignment->refresh()->status);
    }

    public function test_a_user_without_the_permission_is_denied_and_a_viewer_cannot_change(): void
    {
        $assignment = $this->create();
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $this->actingAs($user)->get($this->url(50))->assertForbidden();

        $role = DB::table('roles')->insertGetId(['code' => 'assignment_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ([Permission::VIEW_EMPLOYEES, Permission::VIEW_EMPLOYEE_ASSIGNMENTS] as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
        $this->actingAs($user->fresh());
        $this->get($this->url(50))->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('assignments.data', 1));
        $this->post($this->url(50), $this->input())->assertForbidden();
        $this->patch($this->url(50).'/'.$assignment->id.'/cancel')->assertForbidden();
        $this->assertSame(EmployeeAssignmentStatus::Active, $assignment->refresh()->status);
    }
}
