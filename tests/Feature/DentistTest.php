<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DentistTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/dentists';

    private User $owner;

    private int $employee;

    private int $branch;

    private int $position;

    private int $type;

    private int $facilityType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2030-01-10 08:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $this->type = DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DDS', 'name' => 'Dentist license', 'applies_to' => 'practitioner']);
        $this->facilityType = DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'FAC', 'name' => 'Facility', 'applies_to' => 'facility']);
        $department = DB::table('departments')->insertGetId(['clinic_id' => 50, 'name' => 'Dental']);
        $this->position = DB::table('positions')->insertGetId(['clinic_id' => 50, 'department_id' => $department, 'title' => 'Dentist']);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
        $this->employee = $this->makeEmployee('E-1', $department);
    }

    public function test_register_change_filter_and_audit(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->dentist())->assertSessionHasNoErrors();
        $id = DB::table('dentists')->value('id');
        $this->post(self::URL, $this->dentist(['professional_registration_no' => 'B-2']))->assertSessionHasErrors('employee_id');
        $change = $this->dentist(['license_valid_until' => '2030-01-09']);
        $this->put(self::URL."/{$id}", $change)->assertSessionHasErrors('employee_id');
        unset($change['employee_id']);
        $this->put(self::URL."/{$id}", $change)->assertSessionHasNoErrors();

        $this->get(self::URL.'?license=expired&q=ahmadi')->assertInertia(fn (Assert $page) => $page
            ->has('dentists.data', 1)->where('dentists.data.0.is_expired', true));
        $this->get(self::URL.'?license=valid')->assertInertia(fn (Assert $page) => $page->has('dentists.data', 0));
        $this->get('/platform/tenants/dentists?sort=registration')->assertInertia(fn (Assert $page) => $page
            ->where('canManage', false)->has('dentists.data', 1));
        foreach (['registered', 'updated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.dentist_'.$event, 'clinic_id' => 50]);
        }
    }

    public function test_license_and_ownership_rules(): void
    {
        $this->actingAs($this->owner);
        $this->post(self::URL, $this->dentist(['license_type_id' => $this->facilityType]))->assertSessionHasErrors('license_type_id');
        $this->post('/platform/tenants/clinics/51/dentists', $this->dentist())->assertSessionHasErrors('employee_id');
        $this->post(self::URL, $this->dentist(['professional_status' => 'retired']))->assertSessionHasErrors('professional_status');
        $this->post(self::URL, $this->dentist())->assertSessionHasNoErrors();

        $second = $this->makeEmployee('E-2', DB::table('departments')->value('id'));
        $this->post(self::URL, $this->dentist(['employee_id' => $second, 'professional_registration_no' => 'a-100']))
            ->assertSessionHasErrors('professional_registration_no');
    }

    public function test_assignment_needs_an_eligible_dentist_and_employee_assignment(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->dentist())->assertSessionHasNoErrors();
        $dentist = DB::table('dentists')->value('id');
        $url = self::URL."/{$dentist}/assignments";
        $input = ['branch_id' => $this->branch, 'starts_on' => '2030-02-01', 'ends_on' => null];

        $this->post($url, $input)->assertSessionHasErrors('branch_id');
        $employment = DB::table('employee_branch_assignments')->insertGetId(['clinic_id' => 50, 'employee_id' => $this->employee,
            'branch_id' => $this->branch, 'position_id' => $this->position, 'starts_on' => '2030-01-01', 'status' => 'active', 'is_primary' => false]);

        foreach (['professional_status' => 'suspended', 'license_valid_until' => '2030-01-01'] as $column => $value) {
            $before = DB::table('dentists')->value($column);
            DB::table('dentists')->update([$column => $value]);
            $this->post($url, $input)->assertSessionHasErrors('branch_id');
            DB::table('dentists')->update([$column => $before]);
        }
        $this->post($url, [...$input, 'starts_on' => '2029-12-01'])->assertSessionHasErrors('branch_id');
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->post($url, [...$input, 'starts_on' => '2030-03-01'])->assertSessionHasErrors('starts_on');
        $id = DB::table('dentist_branch_assignments')->value('id');

        // The employment underneath cannot be removed or cut short.
        $employeeUrl = "/platform/tenants/clinics/50/employees/{$this->employee}/assignments/{$employment}";
        $this->patch("{$employeeUrl}/end", ['ends_on' => '2030-12-31'])->assertSessionHasErrors('ends_on');
        $this->patch("{$employeeUrl}/cancel")->assertSessionHasErrors('ends_on');
        $this->put($employeeUrl, ['position_id' => $this->position, 'ends_on' => '2030-12-31', 'is_primary' => false])->assertSessionHasErrors('ends_on');

        $this->put("{$url}/{$id}", ['ends_on' => '2030-06-30'])->assertSessionHasNoErrors();
        $this->patch("{$url}/{$id}/end", ['ends_on' => '2030-07-30'])->assertSessionHasErrors('ends_on');
        $this->patch("{$url}/{$id}/end", ['ends_on' => '2030-05-31'])->assertSessionHasNoErrors();
        $this->put("{$url}/{$id}", ['ends_on' => null])->assertSessionHasErrors('status');
        $this->patch("{$employeeUrl}/end", ['ends_on' => '2030-12-31'])->assertSessionHasNoErrors();
        foreach (['created', 'updated', 'ended'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.dentist_assignment_'.$event]);
        }
        $this->get('/platform/tenants/dentist-assignments?status=ended')->assertInertia(fn (Assert $page) => $page->has('assignments.data', 1));
        $this->get(str_replace('clinics/50', 'clinics/51', $url))->assertNotFound();
    }

    public function test_view_permission_does_not_allow_changes(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'dentist_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_DENTISTS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);

        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, $this->dentist())->assertForbidden();
        $this->get('/platform/tenants/dentist-assignments')->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
    }

    public function test_database_guards_type_identity_and_history(): void
    {
        $row = ['clinic_id' => 50, 'employee_id' => $this->employee, 'professional_registration_no' => 'A-100',
            'license_country_code' => 'AF', 'license_type_id' => $this->type, 'professional_status' => 'active'];
        $id = DB::table('dentists')->insertGetId($row);
        $assignment = ['clinic_id' => 50, 'dentist_id' => $id, 'branch_id' => $this->branch, 'starts_on' => '2030-01-01', 'status' => 'active'];
        DB::table('dentist_branch_assignments')->insert($assignment);

        foreach ([
            fn () => DB::table('dentists')->update(['license_type_id' => $this->facilityType]),
            fn () => DB::table('dentists')->update(['clinic_id' => 51]),
            fn () => DB::table('dentists')->delete(),
            fn () => DB::table('dentist_branch_assignments')->insert($assignment),
            fn () => DB::table('dentist_branch_assignments')->update(['starts_on' => '2029-01-01']),
            fn () => DB::table('dentist_branch_assignments')->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('dentists', 1);
                $this->assertDatabaseCount('dentist_branch_assignments', 1);
            }
        }
    }

    private function makeEmployee(string $number, int $department): int
    {
        return DB::table('employees')->insertGetId(['clinic_id' => 50, 'employee_no' => $number, 'department_id' => $department,
            'position_id' => $this->position, 'first_name' => 'Zahra', 'last_name' => 'Ahmadi', 'hire_date' => '2029-01-01',
            'employment_type' => 'permanent', 'status' => 'active']);
    }

    /** @param array<string, mixed> $override */
    private function dentist(array $override = []): array
    {
        return [...['employee_id' => $this->employee, 'professional_registration_no' => 'A-100', 'license_country_code' => 'AF',
            'license_type_id' => $this->type, 'license_valid_until' => '2031-01-01', 'professional_status' => 'active'], ...$override];
    }
}
