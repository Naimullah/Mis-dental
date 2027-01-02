<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicSetting;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicService;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 26: audit of every setting, the sharing switch, tenant isolation and the filtered list. */
class ClinicSettingsAuditTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-settings';

    private const INPUT = [
        'online_booking_enabled' => true,
        'patient_portal_enabled' => true,
        'appointment_buffer_minutes' => 15,
        'default_dental_numbering_code' => 'universal',
        'default_paper_size' => 'Letter',
        'cross_branch_patient_access_enabled' => true,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
    }

    public function test_creating_a_clinic_audits_the_settings_and_every_change_records_before_and_after(): void
    {
        $this->ensureClinic(50);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $clinic = app(ClinicService::class)->create($owner, [
            'code' => 'AUDIT-CLINIC', 'name' => 'Audit Clinic',
            'facility_type' => 'dental_clinic', 'ownership_type' => 'private',
            'default_locale_code' => Clinic::findOrFail(50)->default_locale_code,
        ]);
        $audit = app(AuditTrail::class);
        $record = $clinic->settings()->sole();

        $created = DB::table('audit_logs')->where(['action' => 'clinic.settings_created', 'clinic_id' => $clinic->id])->sole();
        $this->assertSame((string) $record->id, $created->entity_id);
        $this->assertSame($owner->id, (int) $created->actor_id);
        $this->assertTrue($audit->verify(AuditLog::query()->whereKey($created->id)->sole()));
        $start = DB::table('audit_log_changes')->where('audit_log_id', $created->id)->pluck('new_value', 'field')->all();
        $this->assertEqualsCanonicalizing([
            'online_booking_enabled' => 'false', 'patient_portal_enabled' => 'false',
            'cross_branch_patient_access_enabled' => 'false', 'require_patient_grant' => 'true',
            'appointment_buffer_minutes' => '0', 'default_dental_numbering_code' => 'fdi', 'default_paper_size' => 'A4',
        ], $start);

        $path = self::URL.'/'.$clinic->id;
        $this->actingAs($owner)->put($path, self::INPUT)->assertRedirect($path);
        $event = DB::table('audit_logs')->where(['action' => 'clinic.settings_updated', 'clinic_id' => $clinic->id])->sole();
        $rows = DB::table('audit_log_changes')->where('audit_log_id', $event->id)->get();
        $changes = $rows->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all();
        $this->assertEqualsCanonicalizing([
            'online_booking_enabled' => ['false', 'true'], 'patient_portal_enabled' => ['false', 'true'],
            'cross_branch_patient_access_enabled' => ['false', 'true'],
            'appointment_buffer_minutes' => ['0', '15'], 'default_dental_numbering_code' => ['fdi', 'universal'],
            'default_paper_size' => ['A4', 'Letter'],
        ], $changes);
        foreach ($rows as $row) {
            $this->assertTrue($audit->verifyChange([
                'audit_log_id' => $row->audit_log_id, 'field' => $row->field, 'old_value' => $row->old_value,
                'new_value' => $row->new_value, 'integrity_hash' => $row->integrity_hash,
            ]));
        }

        // Only what changed is recorded, and a save with nothing changed writes no event.
        $this->put($path, [...self::INPUT, 'appointment_buffer_minutes' => 20])->assertRedirect($path);
        $second = DB::table('audit_logs')->where('action', 'clinic.settings_updated')->orderByDesc('occurred_at')->orderByDesc('id')->first();
        $this->assertSame(['appointment_buffer_minutes' => ['15', '20']], DB::table('audit_log_changes')
            ->where('audit_log_id', $second->id)->get()->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all());
        $this->put($path, [...self::INPUT, 'appointment_buffer_minutes' => 20])->assertRedirect($path);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'clinic.settings_updated')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clinic.settings_created')->count());
    }

    public function test_a_failed_audit_detail_undoes_the_creation_of_a_clinic(): void
    {
        $this->ensureClinic(50);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        DB::unprepared("CREATE TRIGGER fixture_refuse_settings_detail BEFORE INSERT ON audit_log_changes WHEN NEW.field = 'default_paper_size' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app(ClinicService::class)->create($owner, [
                'code' => 'ROLLBACK-CLINIC', 'name' => 'Rollback Clinic',
                'facility_type' => 'dental_clinic', 'ownership_type' => 'private',
                'default_locale_code' => Clinic::findOrFail(50)->default_locale_code,
            ]);
            $this->fail('Expected the creation to fail.');
        } catch (\Throwable) {
            $this->assertDatabaseMissing('clinics', ['code' => 'ROLLBACK-CLINIC']);
            $this->assertSame(0, DB::table('clinic_settings')->count());
        } finally {
            DB::unprepared('DROP TRIGGER fixture_refuse_settings_detail');
        }
    }

    public function test_the_sharing_switch_alone_opens_nothing(): void
    {
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->ensureClinic(50);
        DB::table('clinics')->where('id', 50)->update(['status' => 'active']);
        DB::table('clinic_settings')->insert(['clinic_id' => 50, 'cross_branch_patient_access_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $home = $this->branch('HOME');
        $destination = $this->branch('DEST');
        $actor = User::factory()->create(['scope' => 'clinic']);
        $patient = Patient::factory()->registeredAt($home, $actor, 'PT-000001')->create();
        $this->actingAs($actor);
        $policy = app(PatientBranchAccessPolicy::class);
        $allows = fn () => $policy->allowsGrantBasedClinicalAccess($actor, $destination, $patient->id, Permission::VIEW_PATIENTS);

        // Sharing on, but no membership, role or grant at the destination.
        $this->assertFalse($allows());
        // Membership and the clinical permission, but no grant for the patient.
        $this->branchRole($actor, $destination, 'dentist');
        $link = [
            'role_id' => DB::table('roles')->where('code', 'dentist')->value('id'),
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_PATIENTS)->value('id'),
        ];
        DB::table('role_permissions')->insert($link);
        $this->assertFalse($allows());
        // A grant for the patient without the clinical permission.
        $grant = PatientBranchAccess::factory()->forContext($patient, $destination, $actor)->create();
        DB::table('role_permissions')->where($link)->delete();
        $this->assertFalse($allows());
        // Sharing, grant and permission together allow it; switching sharing off closes it again at once.
        DB::table('role_permissions')->insert($link);
        $this->assertTrue($allows());
        DB::table('clinic_settings')->where('clinic_id', 50)->update(['cross_branch_patient_access_enabled' => false]);
        $this->assertFalse($allows());
        $this->assertNotNull($grant->id);
    }

    public function test_another_clinic_cannot_read_or_change_the_settings(): void
    {
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('clinics')->whereIn('id', [50, 51])->update(['status' => 'active']);
        foreach ([50, 51] as $id) {
            DB::table('clinic_settings')->insert(['clinic_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $outsider = User::factory()->create(['scope' => 'clinic']);

        foreach ([self::URL, self::URL.'/51'] as $path) {
            $this->actingAs($outsider)->get($path)->assertForbidden();
        }
        $this->actingAs($outsider)->put(self::URL.'/51', self::INPUT)->assertForbidden();
        $this->actingAs($outsider)->get('/clinic/51/settings')->assertForbidden();
        $this->actingAs($outsider)->put('/clinic/51/settings', self::INPUT)->assertForbidden();
        $this->assertDatabaseHas('clinic_settings', ['clinic_id' => 51, 'cross_branch_patient_access_enabled' => false, 'default_paper_size' => 'A4']);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'clinic.settings_updated')->count());
    }

    public function test_the_list_shows_settings_and_filters_by_numbering_and_sharing(): void
    {
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->ensureClinic(52);
        DB::table('clinic_settings')->insert([
            ['clinic_id' => 50, 'cross_branch_patient_access_enabled' => false, 'default_dental_numbering_code' => 'fdi', 'created_at' => now(), 'updated_at' => now()],
            ['clinic_id' => 51, 'cross_branch_patient_access_enabled' => true, 'default_dental_numbering_code' => 'fdi', 'created_at' => now(), 'updated_at' => now()],
            ['clinic_id' => 52, 'cross_branch_patient_access_enabled' => false, 'default_dental_numbering_code' => 'universal', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $admin = User::factory()->create();
        config(['role-permissions.owner_user_id' => $admin->id]);
        $this->actingAs($admin);

        $list = fn (string $query) => $this->get(self::URL.$query);
        $list('')->assertInertia(fn (Assert $page) => $page->component('platform/tenants/clinic-settings/index')
            ->has('clinics.data', 3)->has('numberingSystems')
            ->where('clinics.data.0.default_dental_numbering_code', 'fdi')
            ->where('filters.numbering', 'all')->where('filters.sharing', 'all'));
        $list('?sharing=on')->assertInertia(fn (Assert $page) => $page->has('clinics.data', 1)->where('clinics.data.0.id', 51)
            ->where('clinics.data.0.cross_branch_patient_access_enabled', true));
        $list('?sharing=off')->assertInertia(fn (Assert $page) => $page->has('clinics.data', 2));
        $list('?numbering=universal')->assertInertia(fn (Assert $page) => $page->has('clinics.data', 1)->where('clinics.data.0.id', 52));
        $list('?numbering=universal&sharing=on')->assertInertia(fn (Assert $page) => $page->has('clinics.data', 0));
        $list('?q=TEST-51&sharing=on')->assertInertia(fn (Assert $page) => $page->has('clinics.data', 1));
        $list('?numbering=nope&sharing=maybe')->assertInertia(fn (Assert $page) => $page->has('clinics.data', 3)
            ->where('filters.numbering', 'all')->where('filters.sharing', 'all'));
        $list('?per_page=10&sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('clinics.data.0.id', 52));
        $this->assertSame(3, ClinicSetting::query()->count());
    }

    private function branch(string $code): ClinicBranch
    {
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        $entity = DB::table('clinic_legal_entities')->where('clinic_id', 50)->value('id') ?? DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 50, 'country_code' => 'AF', 'legal_name' => 'Test Clinic Ltd',
            'registration_number' => 'TEST-50', 'registration_status' => 'registered',
            'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'name' => 'Fixture '.$code, 'code' => $code, 'status' => 'active',
            'time_zone' => 'Asia/Kabul', 'is_main_branch' => $code === 'HOME', 'country_iso2' => 'AF',
            'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]));
    }

    private function branchRole(User $user, ClinicBranch $branch, string $code): void
    {
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active',
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => DB::table('roles')->where('code', $code)->value('id'),
            'assigned_by' => User::factory()->create()->id,
        ]);
    }
}
