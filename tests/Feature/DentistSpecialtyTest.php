<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Dentists\DentistSpecialty;
use App\Models\Permissions\Permission;
use App\Models\Specialties\Specialty;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 110 dentist_specialties: sheet cases, permissions, logical removal and database guards. */
class DentistSpecialtyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    /** @var array<int, int> dentist id per clinic */
    private array $dentists = [];

    private int $ortho;

    private int $endo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $licenseType = DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DENTIST', 'name' => 'Dentist', 'applies_to' => 'practitioner', 'is_active' => true]);
        foreach ([50, 51] as $clinic) {
            $this->ensureClinic($clinic);
            $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Clinical']);
            $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Dentist']);
            $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => 'E-1', 'department_id' => $department,
                'position_id' => $position, 'first_name' => 'Zahra', 'last_name' => 'Ahmadi', 'hire_date' => '2030-01-01',
                'employment_type' => 'permanent', 'status' => 'active']);
            $this->dentists[$clinic] = DB::table('dentists')->insertGetId(['clinic_id' => $clinic, 'employee_id' => $employee,
                'professional_registration_no' => 'R-'.$clinic, 'license_country_code' => 'AF', 'license_type_id' => $licenseType,
                'professional_status' => 'active']);
        }
        $this->ortho = Specialty::factory()->create(['code' => 'ORTHO', 'name' => 'Orthodontics'])->id;
        $this->endo = Specialty::factory()->create(['code' => 'ENDO', 'name' => 'Endodontics'])->id;
        $this->actingAs($this->owner);
    }

    private function url(int $clinic, ?int $dentist = null): string
    {
        return "/platform/tenants/clinics/{$clinic}/dentists/".($dentist ?? $this->dentists[$clinic]).'/specialties';
    }

    public function test_a_valid_add_is_saved_and_audited_and_removal_is_logical(): void
    {
        $dentist = $this->dentists[50];
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho, $this->endo]])->assertSessionHasNoErrors();
        $this->put($this->url(50), ['specialty_ids' => [$this->endo, $this->ortho]])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('dentist_specialties')->where(['dentist_id' => $dentist, 'clinic_id' => 50])->whereNull('deleted_at')->count());
        $this->assertSame(2, AuditLog::where('action', 'clinic.dentist_specialty_added')->count());

        $this->put($this->url(50), ['specialty_ids' => [$this->endo]])->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('dentist_specialties')->where(['dentist_id' => $dentist, 'specialty_id' => $this->ortho])->value('deleted_at'));
        $this->put($this->url(50), ['specialty_ids' => [$this->endo, $this->ortho]])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('dentist_specialties', 2);
        $this->assertSame(3, AuditLog::where('action', 'clinic.dentist_specialty_added')->count());
        $this->assertSame(1, AuditLog::where('action', 'clinic.dentist_specialty_removed')->count());

        foreach (AuditLog::where('entity_type', 'dentist_specialty')->get() as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_the_dentist_page_lists_only_current_specialties_of_its_clinic(): void
    {
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho, $this->endo]]);
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho]]);
        $this->put($this->url(51), ['specialty_ids' => [$this->endo]]);

        $this->get('/platform/tenants/clinics/50/dentists')->assertInertia(fn (Assert $page) => $page
            ->where('canViewSpecialties', true)->where('canManageSpecialties', true)->has('specialtyOptions', 2)
            ->where('dentistSpecialties.'.$this->dentists[50], [$this->ortho])
            ->missing('dentistSpecialties.'.$this->dentists[51]));
    }

    public function test_another_clinics_dentist_cannot_be_linked_or_changed_and_input_is_checked(): void
    {
        $this->put($this->url(50, $this->dentists[51]), ['specialty_ids' => [$this->ortho]])->assertNotFound();
        $this->put($this->url(51, $this->dentists[50]), ['specialty_ids' => []])->assertNotFound();
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho], 'clinic_id' => 51, 'dentist_id' => $this->dentists[51]])
            ->assertSessionHasErrors(['clinic_id', 'dentist_id']);
        $this->put($this->url(50), [])->assertSessionHasErrors('specialty_ids');
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho, $this->ortho]])->assertSessionHasErrors('specialty_ids.0');
        $this->put($this->url(50), ['specialty_ids' => [999]])->assertSessionHasErrors('specialty_ids');
        $this->assertDatabaseCount('dentist_specialties', 0);
        $this->assertSame(0, AuditLog::where('entity_type', 'dentist_specialty')->count());
    }

    public function test_inactive_specialties_terminated_employees_and_closed_clinics(): void
    {
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho]])->assertSessionHasNoErrors();
        DB::table('specialties')->where('id', $this->endo)->update(['is_active' => false]);
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho, $this->endo]])->assertSessionHasErrors('specialty_ids');

        // A specialty deactivated after it was given stays until it is removed.
        DB::table('specialties')->where('id', $this->ortho)->update(['is_active' => false]);
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho]])->assertSessionHasNoErrors();
        DB::table('specialties')->update(['is_active' => true]);

        DB::table('employees')->where('clinic_id', 50)->update(['status' => 'terminated']);
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho, $this->endo]])->assertSessionHasErrors('specialty_ids');
        $this->put($this->url(50), ['specialty_ids' => []])->assertSessionHasNoErrors();

        DB::table('clinics')->where('id', 51)->update(['status' => 'closed']);
        $this->put($this->url(51), ['specialty_ids' => [$this->ortho]])->assertSessionHasErrors('specialty_ids');
        $this->assertDatabaseCount('dentist_specialties', 1);
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'ds_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        $grant = fn (string $code) => DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);

        $grant(Permission::VIEW_DENTISTS);
        $this->actingAs($user);
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho]])->assertForbidden();
        $this->get('/platform/tenants/clinics/50/dentists')->assertInertia(fn (Assert $page) => $page
            ->where('canViewSpecialties', false)->has('specialtyOptions', 0)->where('dentistSpecialties', []));

        $grant(Permission::VIEW_DENTIST_SPECIALTIES);
        $this->actingAs($user->fresh());
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho]])->assertForbidden();
        $this->get('/platform/tenants/clinics/50/dentists')->assertInertia(fn (Assert $page) => $page
            ->where('canViewSpecialties', true)->where('canManageSpecialties', false));
        $this->assertDatabaseCount('dentist_specialties', 0);
    }

    public function test_an_audit_failure_rolls_the_change_back(): void
    {
        DB::unprepared("CREATE TRIGGER stop_ds_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'dentist_specialty' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->put($this->url(50), ['specialty_ids' => [$this->ortho]])->assertServerError();
        $this->assertDatabaseCount('dentist_specialties', 0);
    }

    public function test_the_database_guards_keys_ownership_and_deletes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(dentist_specialties)'), 'name');
        $this->assertSame(['dentist_id', 'specialty_id', 'clinic_id', 'deleted_at'], $columns);
        DentistSpecialty::factory()->create(['dentist_id' => $this->dentists[50], 'clinic_id' => 50, 'specialty_id' => $this->ortho]);
        $row = ['dentist_id' => $this->dentists[50], 'specialty_id' => $this->ortho, 'clinic_id' => 50];
        foreach ([
            fn () => DB::table('dentist_specialties')->insert($row),
            fn () => DB::table('dentist_specialties')->insert([...$row, 'specialty_id' => $this->endo, 'clinic_id' => 51]),
            fn () => DB::table('dentist_specialties')->insert([...$row, 'specialty_id' => 999]),
            fn () => DB::table('dentist_specialties')->update(['specialty_id' => $this->endo]),
            fn () => DB::table('dentist_specialties')->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('dentist_specialties', 1);
            }
        }
    }
}
