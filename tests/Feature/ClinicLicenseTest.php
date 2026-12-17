<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicLicense;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicLicenseService;
use App\Services\Clinics\ClinicService;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** T01.06 clinic licenses: legal entity licenses with a pending, verified or rejected decision. */
class ClinicLicenseTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-licenses';

    private User $owner;

    private int $entity;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(80);
        $this->ensureClinic(81);
        foreach (['AF' => 'Afghanistan', 'PK' => 'Pakistan'] as $iso => $name) {
            DB::table('countries')->updateOrInsert(['iso2' => $iso], ['english_name' => $name, 'is_active' => true]);
        }
        $this->entity = $this->makeEntity(80, 'AF');
        $this->type = $this->makeType('AF', 'moph_clinic');
    }

    private function makeEntity(int $clinic, string $country, string $status = 'draft'): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => $country, 'legal_name' => 'Entity '.$clinic.$country,
            'registration_number' => $status === 'draft' ? null : 'R-1', 'registered_at' => $status === 'draft' ? null : '2020-01-01',
            'registration_status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makeType(string $country, string $code, string $appliesTo = 'legal_entity', bool $active = true): int
    {
        return DB::table('license_types')->insertGetId([
            'country_code' => $country, 'code' => $code, 'name' => 'Type '.$code, 'applies_to' => $appliesTo, 'is_active' => $active,
        ]);
    }

    private function row(array $override = []): array
    {
        return ['clinic_id' => 80, 'legal_entity_id' => $this->entity, 'license_type_id' => $this->type, 'license_number' => 'L-1',
            'issued_on' => '2025-01-01', 'expires_on' => '2030-01-01', 'verification_status' => 'pending', 'created_at' => now(), ...$override];
    }

    private function input(array $override = []): array
    {
        return ['legal_entity_id' => $this->entity, 'license_type_id' => $this->type, 'license_number' => 'MOPH-100',
            'issued_on' => '2025-01-01', 'expires_on' => '2030-01-01', ...$override];
    }

    private function service(): ClinicLicenseService
    {
        return app(ClinicLicenseService::class);
    }

    public function test_database_constraints_and_decision_rules(): void
    {
        $id = DB::table('clinic_licenses')->insertGetId($this->row());
        DB::table('clinic_licenses')->where('id', $id)->update(['license_number' => 'L-1B', 'expires_on' => null]);
        $other = $this->makeEntity(81, 'AF');
        $pk = $this->makeEntity(80, 'PK');
        $facility = $this->makeType('AF', 'facility_only', 'facility');

        foreach ([
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'L-1B'])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => ' '])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'X', 'verification_status' => 'expired'])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'X', 'issued_on' => '2025-05-01', 'expires_on' => '2025-04-01'])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'X', 'issued_on' => 'not a date'])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'X', 'legal_entity_id' => $other])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'X', 'legal_entity_id' => $pk])),
            fn () => DB::table('clinic_licenses')->insert($this->row(['license_number' => 'X', 'license_type_id' => $facility])),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['clinic_id' => 81]),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['legal_entity_id' => $other]),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['created_at' => now()->addDay()]),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['verification_status' => 'pending', 'id' => 999]),
            fn () => DB::table('clinic_licenses')->where('id', $id)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_licenses', 1);
            }
        }

        DB::table('clinic_licenses')->where('id', $id)->update(['verification_status' => 'verified']);
        foreach ([
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['license_number' => 'CHANGED']),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['expires_on' => '2031-01-01']),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['verification_status' => 'pending']),
            fn () => DB::table('clinic_licenses')->where('id', $id)->update(['verification_status' => 'rejected']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to freeze a verified license.');
            } catch (QueryException) {
                $this->assertSame('verified', DB::table('clinic_licenses')->where('id', $id)->value('verification_status'));
            }
        }
    }

    public function test_the_model_refuses_delete_and_moving(): void
    {
        $license = $this->service()->save($this->owner, Clinic::findOrFail(80), null, $this->input());
        $this->assertNotNull($license->created_at);

        $license->clinic_id = 81;
        try {
            $license->save();
            $this->fail('The model accepted moving a license.');
        } catch (LogicException) {
            $this->assertSame(80, (int) DB::table('clinic_licenses')->where('id', $license->id)->value('clinic_id'));
        }

        $this->expectException(LogicException::class);
        $license->delete();
    }

    public function test_create_edit_verify_and_reject_are_validated_and_audited(): void
    {
        $this->post(self::URL.'/80', $this->input())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->post(self::URL.'/80', $this->input())->assertForbidden();

        $this->actingAs($this->owner);
        $this->post(self::URL.'/80', $this->input(['license_number' => '  MOPH-100  ']))->assertRedirect();
        $license = ClinicLicense::query()->sole();
        $this->assertSame('MOPH-100', $license->license_number);
        $this->assertSame('pending', $license->verification_status->value);
        $this->assertNull($license->document_storage_key);
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'clinic.license_created', 'clinic_id' => 80, 'actor_id' => $this->owner->id, 'entity_id' => (string) $license->id])->count());

        $this->postJson(self::URL.'/80', $this->input())->assertUnprocessable()->assertJsonValidationErrors('license_number');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'legal_entity_id' => $this->makeEntity(81, 'AF')]))
            ->assertUnprocessable()->assertJsonValidationErrors('legal_entity_id');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'license_type_id' => $this->makeType('PK', 'pk_type')]))
            ->assertUnprocessable()->assertJsonValidationErrors('license_type_id');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'license_type_id' => $this->makeType('AF', 'fac', 'facility')]))
            ->assertUnprocessable()->assertJsonValidationErrors('license_type_id');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'license_type_id' => $this->makeType('AF', 'off', 'legal_entity', false)]))
            ->assertUnprocessable()->assertJsonValidationErrors('license_type_id');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'expires_on' => '2024-12-31']))
            ->assertUnprocessable()->assertJsonValidationErrors('expires_on');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => "Bad\u{202E}", 'issued_on' => '01/02/2025']))
            ->assertUnprocessable()->assertJsonValidationErrors(['license_number', 'issued_on']);
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'verification_status' => 'verified', 'document_storage_key' => 'x', 'clinic_id' => 81]))
            ->assertUnprocessable()->assertJsonValidationErrors(['verification_status', 'document_storage_key', 'clinic_id']);
        $retired = $this->makeEntity(80, 'AF', 'retired');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'A', 'legal_entity_id' => $retired]))
            ->assertUnprocessable()->assertJsonValidationErrors('legal_entity_id');
        $this->assertSame(1, ClinicLicense::count());

        $path = self::URL.'/80/'.$license->id;
        $edit = ['license_number' => 'MOPH-101', 'issued_on' => '2025-01-01', 'expires_on' => ''];
        $this->put($path, $edit)->assertRedirect();
        $this->put($path, $edit)->assertRedirect();
        $this->assertSame('MOPH-101', $license->fresh()->license_number);
        $this->assertNull($license->fresh()->expires_on);
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'clinic.license_updated', 'entity_id' => (string) $license->id])->count());
        $this->putJson($path, $this->input(['license_number' => 'MOPH-101']))->assertUnprocessable()->assertJsonValidationErrors(['legal_entity_id', 'license_type_id']);
        $this->put(self::URL.'/81/'.$license->id, $edit)->assertNotFound();

        $this->patch($path.'/verify')->assertRedirect();
        $this->assertSame('verified', $license->fresh()->verification_status->value);
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'clinic.license_verified', 'actor_id' => $this->owner->id])->count());
        $this->patchJson($path.'/reject')->assertUnprocessable()->assertJsonValidationErrors('verification_status');
        $this->putJson($path, $edit)->assertUnprocessable()->assertJsonValidationErrors('verification_status');

        $second = $this->service()->save($this->owner, Clinic::findOrFail(80), null, $this->input(['license_number' => 'Old', 'issued_on' => '2000-01-01', 'expires_on' => '2001-01-01']));
        $this->patchJson(self::URL.'/80/'.$second->id.'/verify')->assertUnprocessable()->assertJsonValidationErrors('verification_status');
        $this->patch(self::URL.'/80/'.$second->id.'/reject')->assertRedirect();
        $this->assertSame('rejected', $second->fresh()->verification_status->value);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clinic.license_rejected')->count());
    }

    public function test_manage_and_verify_are_separate_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $roleId = DB::table('roles')->insertGetId(['clinic_id' => null, 'code' => 'license_clerk', 'name' => 'License clerk', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now()]);
        $grant = fn (string $code) => DB::table('role_permissions')->insert([
            'role_id' => $roleId, 'permission_id' => (int) DB::table('permissions')->where('code', $code)->value('id'),
        ]);
        $license = $this->service()->save($this->owner, Clinic::findOrFail(80), null, $this->input());
        $path = self::URL.'/80/'.$license->id;
        $edit = ['license_number' => 'N', 'issued_on' => '2025-01-01'];

        $this->actingAs($user)->get(self::URL)->assertForbidden();
        $grant(Permission::VIEW_CLINIC_LICENSES);
        $this->actingAs($user)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('canVerify', false));
        $this->actingAs($user)->putJson($path, $edit)->assertForbidden();
        $this->actingAs($user)->patchJson($path.'/verify')->assertForbidden();

        $grant(Permission::MANAGE_CLINIC_LICENSES);
        $this->actingAs($user)->put($path, $edit)->assertRedirect();
        $this->actingAs($user)->patchJson($path.'/verify')->assertForbidden();
        $this->assertSame('pending', $license->fresh()->verification_status->value);

        $grant(Permission::VERIFY_CLINIC_LICENSES);
        $this->actingAs($user)->patch($path.'/verify')->assertRedirect();
        $this->assertSame('verified', $license->fresh()->verification_status->value);
    }

    public function test_a_closed_clinic_is_frozen(): void
    {
        $this->actingAs($this->owner);
        $license = $this->service()->save($this->owner, Clinic::findOrFail(80), null, $this->input());
        app(ClinicService::class)->close($this->owner, 80);

        $this->putJson(self::URL.'/80/'.$license->id, ['license_number' => 'New', 'issued_on' => '2025-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson(self::URL.'/80/'.$license->id.'/verify')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson(self::URL.'/80', $this->input(['license_number' => 'Late']))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(1, ClinicLicense::count());
    }

    public function test_listing_search_filters_sorting_and_no_delete_route(): void
    {
        $this->actingAs($this->owner);
        $clinic = Clinic::findOrFail(80);
        $this->service()->save($this->owner, $clinic, null, $this->input(['license_number' => 'AAA-1', 'issued_on' => '2000-01-01', 'expires_on' => '2001-01-01']));
        $soon = $this->service()->save($this->owner, $clinic, null, $this->input(['license_number' => 'BBB_2', 'expires_on' => today()->addDays(30)->toDateString()]));
        $none = $this->service()->save($this->owner, $clinic, null, $this->input(['license_number' => 'CCC-3', 'expires_on' => null]));
        $this->patch(self::URL.'/80/'.$soon->id.'/verify')->assertRedirect();

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinic-licenses/index')->where('licenses.total', 3)
            ->where('licenses.data.0.license_number', 'AAA-1')->where('licenses.data.2.license_number', 'CCC-3')
            ->where('licenses.data.0.license_type_name', 'Type moph_clinic')->has('licenseTypes', 1)->has('statuses', 3));
        $this->get(self::URL.'?sort=expires_on&dir=desc')->assertInertia(fn (Assert $page) => $page
            ->where('licenses.data.0.license_number', 'BBB_2')->where('licenses.data.2.license_number', 'CCC-3'));
        $this->get(self::URL.'?q=bbb_')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 0));
        $this->get(self::URL.'?status=verified')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 1));
        $this->get(self::URL.'?expiry=expired')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 1)->where('licenses.data.0.license_number', 'AAA-1'));
        $this->get(self::URL.'?expiry=expiring')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 1)->where('licenses.data.0.license_number', 'BBB_2'));
        $this->get(self::URL.'?expiry=valid')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 2));
        $this->get(self::URL.'?clinic=81')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 0));
        $this->get(self::URL.'?type='.$this->type)->assertInertia(fn (Assert $page) => $page->where('licenses.total', 3));
        $this->get(self::URL.'?sort=id;drop&per_page=7&expiry=never')->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'expires_on')->where('filters.per_page', 25)->where('filters.expiry', ''));

        $this->delete(self::URL.'/80/'.$none->id)->assertStatus(405);
    }
}
