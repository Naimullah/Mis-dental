<?php

namespace Tests\Feature;

use App\Models\Employees\EmployeeSalaryStructure;
use App\Models\Users\User;
use App\Policies\EmployeeSalaryStructurePolicy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class EmployeeSalaryStructureTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/employee-salary-structures';

    private User $actor;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (EmployeeSalaryStructurePolicy::ACTIONS as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            ]);
        }
        $this->actingAs($this->actor);
        $this->employee = $this->employee(50);
    }

    private function employee(int $clinic): int
    {
        $this->ensureClinic($clinic);
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Test']);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead']);

        return DB::table('employees')->insertGetId([
            'clinic_id' => $clinic, 'employee_no' => 'E-101', 'first_name' => 'Test', 'last_name' => 'Person',
            'department_id' => $department, 'position_id' => $position, 'hire_date' => '2025-01-01',
            'employment_type' => 'permanent', 'status' => 'active',
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'employee_id' => $this->employee, 'base_salary' => '12345.675', 'fixed_allowance' => '987.655',
            'currency_code' => 'AFN', 'effective_from' => '2026-01-01', 'effective_to' => '2026-01-31',
        ];
    }

    private function revoke(string $key): void
    {
        DB::table('role_permissions')->where('permission_id',
            DB::table('permissions')->where('code', EmployeeSalaryStructurePolicy::ACTIONS[$key])->value('id'))->delete();
    }

    public function test_create_approve_edit_rounds_without_logging_amounts(): void
    {
        DB::enableQueryLog();
        try {
            $this->post(self::URL, $this->payload())->assertSessionHasNoErrors();
            $row = EmployeeSalaryStructure::query()->sole();
            $this->assertSame('12345.6800', $row->base_salary);
            $this->assertSame('987.6600', $row->fixed_allowance);
            $this->assertArrayNotHasKey('base_salary', $row->toArray());
            $url = self::URL.'/'.$row->id;
            $this->get(self::URL.'?q=test%20person&currency=AFN&on=2026-01-31')->assertInertia(fn (Assert $p) => $p
                ->component('clinic/employee-salary-structures/index')->where('rows.total', 1)
                ->where('rows.data.0.base_salary', '12345.6800')->where('rows.data.0.revision', $row->revision())
                ->where('clinicContext.salaryStructures', true)->has('employees', 1));
            $this->patch($url.'/approve', ['revision' => $row->revision()])->assertSessionHasNoErrors();
            $this->assertSame($this->actor->id, $row->fresh()->approved_by);
            $change = $this->payload();
            unset($change['employee_id']);
            $change['base_salary'] = '67890.125';
            $this->put($url, $change + ['revision' => $row->revision()])->assertSessionHasErrors('revision');
            $this->put($url, $change + ['revision' => $row->fresh()->revision()])->assertSessionHasNoErrors();
            $this->assertNull($row->fresh()->approved_by);
            $this->assertSame('67890.1300', $row->fresh()->base_salary);
            foreach (['create', 'approve', 'update'] as $action) {
                $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.salary_'.$action, 'clinic_id' => 50,
                    'actor_id' => $this->actor->id, 'entity_id' => (string) $row->id, 'scope' => 'clinic']);
            }
            $logs = json_encode([DB::getQueryLog(), DB::table('audit_logs')->where('entity_type', 'employee_salary_structure')->get()], JSON_THROW_ON_ERROR);
            foreach (['12345.6', '987.6', '67890.1'] as $needle) {
                $this->assertStringNotContainsString($needle, $logs);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_no_cross_clinic_link_read_write_or_approver_injection(): void
    {
        $foreign = $this->employee(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $row = EmployeeSalaryStructure::factory()->create(['clinic_id' => 51, 'employee_id' => $foreign]);
        $this->post(self::URL, [...$this->payload(), 'employee_id' => $foreign])->assertSessionHasErrors('employee_id');
        $this->post(self::URL, $this->payload() + ['approved_by' => $this->actor->id, 'clinic_id' => 51])->assertSessionHasErrors(['approved_by', 'clinic_id']);
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->has('rows.data', 0)->has('employees', 1)->where('employees.0.id', $this->employee));
        $other = '/clinic/51/employee-salary-structures';
        $this->get($other)->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('errors/forbidden')->missing('rows'));
        $this->post($other, $this->payload())->assertForbidden();
        $version = ['revision' => $row->revision()];
        $url = self::URL.'/'.$row->id;
        $change = $this->payload();
        unset($change['employee_id']);
        $this->put($url, $version + $change)->assertNotFound();
        $this->patch($url.'/approve', $version)->assertNotFound();
        $this->delete($url, $version)->assertNotFound();
        $this->patch($url.'/restore', $version)->assertNotFound();
        $this->assertDatabaseCount('employee_salary_structures', 1);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'employee_salary_structure']);
        $this->assertFalse($row->fresh()->trashed());
    }

    public function test_sensitive_permission_is_required_even_with_other_grants(): void
    {
        $row = EmployeeSalaryStructure::factory()->create(['clinic_id' => 50, 'employee_id' => $this->employee]);
        $this->revoke('view_sensitive');
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->has('rows.data', 1)
            ->missing('rows.data.0.base_salary')->missing('rows.data.0.fixed_allowance')->missing('rows.data.0.revision')
            ->where('can.create', false)->where('can.update', false)->where('can.approve', false)->has('employees', 0));
        $this->post(self::URL, $this->payload())->assertForbidden();
        $this->delete(self::URL.'/'.$row->id, ['revision' => $row->revision()])->assertForbidden();
        $this->revoke('view');
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
    }

    public function test_period_boundaries_archive_and_restore_conflict(): void
    {
        $this->post(self::URL, $this->payload())->assertSessionHasNoErrors();
        $first = EmployeeSalaryStructure::query()->sole();
        $next = [...$this->payload(), 'effective_from' => '2026-02-01', 'effective_to' => null];
        $this->post(self::URL, [...$next, 'effective_from' => '2026-01-31'])->assertSessionHasErrors('effective_from');
        $this->post(self::URL, $next)->assertSessionHasNoErrors();
        $this->post(self::URL, [...$next, 'effective_from' => '2030-01-01'])->assertSessionHasErrors('effective_from');
        $url = self::URL.'/'.$first->id;
        $change = $this->payload();
        unset($change['employee_id']);
        $this->put($url, [...$change, 'revision' => $first->revision(), 'effective_to' => '2026-02-01'])->assertSessionHasErrors('effective_from');
        config(['employee_salaries.held_ids' => [$first->id]]);
        $this->delete($url, ['revision' => $first->revision()])->assertSessionHasErrors('revision');
        config(['employee_salaries.held_ids' => []]);
        $this->delete($url, ['revision' => $first->revision()])->assertSessionHasNoErrors();
        $this->assertSoftDeleted($first);
        $this->get(self::URL.'?archived=1')->assertInertia(fn (Assert $p) => $p->has('rows.data', 1)->where('rows.data.0.revision', $first->fresh()->revision()));
        $this->post(self::URL, $this->payload())->assertSessionHasNoErrors();
        $restore = ['revision' => $first->fresh()->revision()];
        $this->patch($url.'/restore', $restore)->assertSessionHasErrors('effective_from');
        $replacement = EmployeeSalaryStructure::query()->latest('id')->firstOrFail();
        $this->delete(self::URL.'/'.$replacement->id, ['revision' => $replacement->revision()])->assertSessionHasNoErrors();
        $this->patch($url.'/restore', $restore)->assertSessionHasNoErrors();
        $this->assertFalse($first->fresh()->trashed());
        $this->assertNull($first->fresh()->approved_by);
        foreach (['delete', 'restore'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.salary_'.$event, 'entity_id' => (string) $first->id]);
        }
    }

    public function test_listing_sorts_and_paginates_without_pay_filters(): void
    {
        foreach (range(1, 21) as $month) {
            EmployeeSalaryStructure::factory()->create(['clinic_id' => 50, 'employee_id' => $this->employee,
                'effective_from' => sprintf('%d-01-01', 2000 + $month), 'effective_to' => sprintf('%d-12-31', 2000 + $month)]);
        }
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->where('rows.total', 21)->has('rows.data', 20)
            ->where('rows.data.0.effective_from', '2021-01-01'));
        $this->get(self::URL.'?sort=effective_from&direction=asc&page=2')->assertInertia(fn (Assert $p) => $p
            ->has('rows.data', 1)->where('rows.data.0.effective_from', '2021-01-01'));
        $this->get(self::URL.'?sort=base_salary')->assertSessionHasErrors('sort');
    }

    public function test_validation_precision_and_no_flashed_pay(): void
    {
        $this->post(self::URL, [...$this->payload(), 'effective_to' => '2025-12-31', 'fixed_allowance' => '-1'])
            ->assertSessionHasErrors(['effective_to', 'fixed_allowance'])->assertSessionMissing('_old_input.base_salary')->assertSessionMissing('_old_input.fixed_allowance');
        $this->post(self::URL, [...$this->payload(), 'base_salary' => '999999999999999.99999'])->assertSessionHasErrors('base_salary');
        DB::table('currencies')->insert(['code' => 'JPY', 'english_name' => 'Yen', 'minor_units' => 0, 'is_active' => true]);
        $this->post(self::URL, [...$this->payload(), 'currency_code' => 'JPY', 'base_salary' => '50.5'])->assertSessionHasNoErrors();
        $this->assertSame('51.0000', EmployeeSalaryStructure::query()->sole()->base_salary);
    }

    public function test_database_guards_and_audit_failure_rollback(): void
    {
        $foreign = $this->employee(51);
        DB::statement("CREATE TEMP TRIGGER fail_salary_audit BEFORE INSERT ON audit_logs
            WHEN NEW.entity_type = 'employee_salary_structure' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        $this->post(self::URL, $this->payload())->assertSessionHasErrors('revision');
        $this->assertDatabaseCount('employee_salary_structures', 0);
        $row = EmployeeSalaryStructure::factory()->create(['clinic_id' => 50, 'employee_id' => $this->employee]);
        $table = DB::table('employee_salary_structures');
        $fields = $this->payload() + ['clinic_id' => 50];
        foreach ([
            fn () => $table->insert($fields),
            fn () => $table->insert([...$fields, 'employee_id' => $foreign]),
            fn () => $table->update(['clinic_id' => 51, 'employee_id' => $foreign]),
            fn () => $table->update(['effective_to' => '2024-01-01']),
            fn () => $table->delete(),
        ] as $invalid) {
            try {
                DB::transaction($invalid);
                $this->fail('Invalid direct salary write succeeded.');
            } catch (QueryException) {
                $this->assertSame(50, $row->fresh()->clinic_id);
            }
        }
    }
}
