<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Dentists\DentistServiceCompetency;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 111 dentist_service_competencies: sheet cases, permissions, logical removal and database guards. */
class DentistCompetencyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    /** @var array<int, int> dentist id per clinic */
    private array $dentists = [];

    /** @var array<int, array{0: int, 1: int}> two service ids per clinic */
    private array $services = [];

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
            $this->services[$clinic] = [$this->service($clinic, 'EXAM'), $this->service($clinic, 'FILL')];
        }
        $this->actingAs($this->owner);
    }

    private function service(int $clinic, string $code): int
    {
        return DB::table('clinic_services')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'display_name' => $code.' service', 'is_active' => true]);
    }

    private function url(int $clinic, ?int $dentist = null): string
    {
        return "/platform/tenants/clinics/{$clinic}/dentists/".($dentist ?? $this->dentists[$clinic]).'/competencies';
    }

    public function test_a_valid_add_is_saved_and_audited_and_removal_switches_is_active_off(): void
    {
        [$exam, $fill] = $this->services[50];
        $this->put($this->url(50), ['service_ids' => [$exam, $fill]])->assertSessionHasNoErrors();
        $this->put($this->url(50), ['service_ids' => [$fill, $exam]])->assertSessionHasNoErrors();
        $this->put($this->url(50), ['service_ids' => [$fill]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('dentist_service_competencies', ['clinic_id' => 50, 'clinic_service_id' => $exam, 'is_active' => false]);
        $this->put($this->url(50), ['service_ids' => [$fill, $exam]])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('dentist_service_competencies', 2);
        $this->assertSame(3, AuditLog::where('action', 'clinic.dentist_competency_added')->count());
        $this->assertSame(1, AuditLog::where('action', 'clinic.dentist_competency_removed')->count());
        foreach (AuditLog::where('entity_type', 'dentist_service_competency')->get() as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_another_clinics_dentist_or_service_cannot_be_linked_or_changed(): void
    {
        [$exam] = $this->services[50];
        [$foreign] = $this->services[51];
        $this->put($this->url(50), ['service_ids' => [$foreign]])->assertSessionHasErrors('service_ids');
        $this->put($this->url(50), ['service_ids' => [$exam, $foreign]])->assertSessionHasErrors('service_ids');
        $this->put($this->url(50, $this->dentists[51]), ['service_ids' => [$exam]])->assertNotFound();
        $this->put($this->url(51, $this->dentists[50]), ['service_ids' => []])->assertNotFound();
        $this->put($this->url(50), ['service_ids' => [$exam], 'clinic_id' => 51, 'dentist_id' => 1])->assertSessionHasErrors(['clinic_id', 'dentist_id']);
        $this->put($this->url(50), [])->assertSessionHasErrors('service_ids');
        $this->put($this->url(50), ['service_ids' => [$exam, $exam]])->assertSessionHasErrors('service_ids.0');
        $this->assertDatabaseCount('dentist_service_competencies', 0);
        $this->assertSame(0, AuditLog::where('entity_type', 'dentist_service_competency')->count());
    }

    public function test_inactive_services_terminated_employees_and_closed_clinics(): void
    {
        [$exam, $fill] = $this->services[50];
        $this->put($this->url(50), ['service_ids' => [$exam]])->assertSessionHasNoErrors();
        DB::table('clinic_services')->where('id', $fill)->update(['is_active' => false]);
        $this->put($this->url(50), ['service_ids' => [$exam, $fill]])->assertSessionHasErrors('service_ids');
        DB::table('clinic_services')->where('id', $exam)->update(['is_active' => false]);
        $this->put($this->url(50), ['service_ids' => [$exam]])->assertSessionHasNoErrors();
        DB::table('clinic_services')->update(['is_active' => true]);

        DB::table('employees')->where('clinic_id', 50)->update(['status' => 'terminated']);
        $this->put($this->url(50), ['service_ids' => [$exam, $fill]])->assertSessionHasErrors('service_ids');
        $this->put($this->url(50), ['service_ids' => []])->assertSessionHasNoErrors();

        DB::table('clinics')->where('id', 51)->update(['status' => 'closed']);
        $this->put($this->url(51), ['service_ids' => [$this->services[51][0]]])->assertSessionHasErrors('service_ids');
        $this->assertDatabaseCount('dentist_service_competencies', 1);
    }

    public function test_the_dentist_page_offers_only_its_clinics_services_and_current_competencies(): void
    {
        [$exam, $fill] = $this->services[50];
        $this->put($this->url(50), ['service_ids' => [$exam, $fill]]);
        $this->put($this->url(50), ['service_ids' => [$exam]]);

        $this->get('/platform/tenants/clinics/50/dentists')->assertInertia(fn (Assert $page) => $page
            ->where('canViewCompetencies', true)->where('canManageCompetencies', true)
            ->has('serviceOptions', 2)->where('dentistCompetencies.'.$this->dentists[50], [$exam]));
        $this->get('/platform/tenants/dentists')->assertInertia(fn (Assert $page) => $page
            ->has('serviceOptions', 0)->where('canManageCompetencies', false)->where('dentistCompetencies', []));
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'dc_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        $grant = fn (string $code) => DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        $input = ['service_ids' => [$this->services[50][0]]];

        $grant(Permission::VIEW_DENTISTS);
        $this->actingAs($user);
        $this->put($this->url(50), $input)->assertForbidden();
        $this->get('/platform/tenants/clinics/50/dentists')->assertInertia(fn (Assert $page) => $page
            ->where('canViewCompetencies', false)->has('serviceOptions', 0)->where('dentistCompetencies', []));

        $grant(Permission::VIEW_DENTIST_SERVICE_COMPETENCIES);
        $this->actingAs($user->fresh());
        $this->put($this->url(50), $input)->assertForbidden();
        $this->get('/platform/tenants/clinics/50/dentists')->assertInertia(fn (Assert $page) => $page
            ->where('canViewCompetencies', true)->where('canManageCompetencies', false));
        $this->assertDatabaseCount('dentist_service_competencies', 0);
    }

    public function test_create_and_update_permissions_are_separate(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $roleFor = function (string $code, string $permission): User {
            $user = User::factory()->create();
            $role = DB::table('roles')->insertGetId(['code' => $code, 'name' => $code, 'scope' => 'platform', 'is_system' => false]);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
            foreach ([Permission::VIEW_DENTISTS, Permission::VIEW_DENTIST_SERVICE_COMPETENCIES, $permission] as $grant) {
                DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $grant)->value('id')]);
            }

            return $user;
        };
        $creator = $roleFor('dc_creator', Permission::CREATE_DENTIST_SERVICE_COMPETENCIES);
        $updater = $roleFor('dc_updater', Permission::UPDATE_DENTIST_SERVICE_COMPETENCIES);
        $input = ['service_ids' => [$this->services[50][0]]];

        $this->actingAs($creator)->put($this->url(50), $input)->assertSessionHasNoErrors();
        $this->put($this->url(50), ['service_ids' => []])->assertForbidden();
        $this->actingAs($updater)->put($this->url(50), ['service_ids' => []])->assertSessionHasNoErrors();
        $this->put($this->url(50), $input)->assertForbidden();
        $this->assertDatabaseHas('dentist_service_competencies', [
            'clinic_id' => 50,
            'clinic_service_id' => $this->services[50][0],
            'is_active' => false,
        ]);
    }

    public function test_an_audit_failure_rolls_the_change_back(): void
    {
        DB::unprepared("CREATE TRIGGER stop_dc_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'dentist_service_competency' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->put($this->url(50), ['service_ids' => [$this->services[50][0]]])->assertServerError();
        $this->assertDatabaseCount('dentist_service_competencies', 0);
    }

    public function test_the_database_guards_keys_ownership_and_deletes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(dentist_service_competencies)'), 'name');
        $this->assertSame(['clinic_id', 'dentist_id', 'clinic_service_id', 'is_active'], $columns);
        $row = ['clinic_id' => 50, 'dentist_id' => $this->dentists[50], 'clinic_service_id' => $this->services[50][0]];
        DentistServiceCompetency::factory()->create($row);
        foreach ([
            fn () => DB::table('dentist_service_competencies')->insert([...$row, 'is_active' => true]),
            fn () => DB::table('dentist_service_competencies')->insert([...$row, 'clinic_service_id' => $this->services[51][0], 'is_active' => true]),
            fn () => DB::table('dentist_service_competencies')->insert([...$row, 'clinic_id' => 51, 'clinic_service_id' => $this->services[51][1], 'is_active' => true]),
            fn () => DB::table('dentist_service_competencies')->update(['clinic_service_id' => $this->services[50][1]]),
            fn () => DB::table('dentist_service_competencies')->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('dentist_service_competencies', 1);
            }
        }
    }
}
