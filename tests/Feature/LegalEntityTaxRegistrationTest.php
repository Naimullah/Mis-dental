<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LegalEntities\LegalEntityTaxRegistration;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\LegalEntityTaxRegistrationService;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LegalEntityTaxRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/clinic/50/legal-entity-tax-registrations';

    private User $admin;

    private User $platformActor;

    private int $branch;

    private int $membership;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insertOrIgnore([
            'iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true,
        ]);
        DB::table('currencies')->insertOrIgnore([
            'code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true,
        ]);
        DB::table('clinics')->whereIn('id', [50, 51])->update(['status' => 'active']);
        $entity = $this->entity(50);
        $this->branch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main', 'status' => 'active',
            'time_zone' => 'Asia/Kabul', 'is_main_branch' => true, 'country_iso2' => 'AF',
            'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
        $this->platformActor = User::factory()->create(['scope' => 'platform']);
        $this->admin = User::factory()->create(['scope' => 'clinic']);
        $this->membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $this->admin->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'), 'is_primary' => true,
        ]);
        $adminRole = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        DB::table('user_branch_roles')->insert([
            'membership_id' => $this->membership, 'role_id' => $adminRole, 'assigned_by' => $this->platformActor->id, 'assigned_at' => now(),
        ]);
        foreach ([
            Permission::VIEW_TAX_REGISTRATIONS_SCOPED,
            Permission::CREATE_TAX_REGISTRATIONS_SCOPED,
            Permission::UPDATE_TAX_REGISTRATIONS_SCOPED,
        ] as $permission) {
            DB::table('role_permissions')->insert([
                'role_id' => $adminRole,
                'permission_id' => DB::table('permissions')->where('code', $permission)->value('id'),
            ]);
        }
    }

    public function test_tax_numbers_are_encrypted_and_registration_history_controls_retirement(): void
    {
        $id = $this->entity(50);
        $other = $this->entity(50);
        $draft = $this->entity(50, 'draft');
        $base = self::URL.'/'.$id;
        $secret = 'TAX-0123456789';
        $input = ['tax_type' => ' VAT ', 'valid_from' => '2020-01-01', 'tax_number' => $secret];
        $this->post($base, $input)->assertRedirect(route('login'));
        $owner = $this->platformActor;
        $this->actingAs($owner)->post($base, $input)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->postJson($base, $input)->assertForbidden();
        $this->actingAs($this->admin)->from(self::URL);
        $this->post($base, [...$input, 'valid_from' => 'invalid'])->assertSessionHasErrors('valid_from')
            ->assertSessionMissing('_old_input.tax_number');
        $this->postJson(self::URL.'/'.$this->entity(51), $input)->assertNotFound();
        $this->postJson(self::URL.'/'.$draft, $input)->assertUnprocessable()->assertJsonValidationErrors('legal_entity');
        $this->post($base, $input)->assertSessionHasNoErrors();

        $record = LegalEntityTaxRegistration::sole();
        $raw = $record->getRawOriginal('tax_number_encrypted');
        $this->assertNotSame($secret, $raw);
        $this->assertSame($secret, Crypt::decryptString($raw));
        $this->assertArrayNotHasKey('tax_number_encrypted', $record->toArray());
        $this->postJson($base, [...$input, 'valid_from' => '2100-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('valid_from');
        $this->get(self::URL.'?q=VAT&status=effective')->assertInertia(fn (Assert $page) => $page
            ->component('clinic/legal-entity-tax-registrations/index')->has('registrations.data', 1)
            ->where('registrations.data.0.tax_type', 'vat')->missing('registrations.data.0.tax_number_encrypted'))
            ->assertDontSee($raw)->assertDontSee($secret);
        $this->get(self::URL.'?q='.$secret)->assertInertia(fn (Assert $page) => $page->has('registrations.data', 0));

        $retire = '/platform/tenants/clinic-legal-entities/50/'.$id.'/retire';
        $close = $base.'/'.$record->id.'/close';
        $this->actingAs($owner)->patchJson($retire)->assertUnprocessable()->assertJsonValidationErrors('registration_status');
        $this->actingAs($this->admin)->patchJson(self::URL.'/'.$other.'/'.$record->id.'/close', ['valid_until' => '2020-12-31'])->assertNotFound();
        $this->patchJson($close, ['valid_until' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
        $this->patch($close, ['valid_until' => '2020-12-31'])->assertSessionHasNoErrors();
        $this->patch($close, ['valid_until' => '2020-12-31'])->assertSessionHasNoErrors();
        $this->patchJson($close, ['valid_until' => '2021-01-01'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
        $this->postJson($base, [...$input, 'valid_from' => '2020-12-31'])->assertUnprocessable()->assertJsonValidationErrors('valid_from');
        $this->post($base, [...$input, 'valid_from' => '2021-01-01', 'valid_until' => '2021-12-31'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->patch($retire)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->postJson($base, [...$input, 'valid_from' => '2100-01-01'])->assertUnprocessable()->assertJsonValidationErrors('legal_entity');

        $this->assertSame(2, DB::table('audit_logs')->where('action', 'clinic.tax_registration_created')->where('clinic_id', 50)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clinic.tax_registration_closed')->where('clinic_id', 50)->count());
        foreach (AuditLog::where('entity_type', 'legal_entity_tax_registration')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($this->admin->id, (int) $log->actor_id);
            $this->assertSame('clinic', $log->scope);
        }
        $audit = DB::table('audit_logs')->get()->toJson().DB::table('audit_log_changes')->get()->toJson();
        $this->assertStringNotContainsString($secret, $audit);
        $this->assertStringNotContainsString($raw, $audit);
    }

    public function test_database_blocks_overlaps_cross_clinic_writes_and_rewriting_history(): void
    {
        $id = $this->entity(50);
        $table = DB::table('legal_entity_tax_registrations');
        $base = ['clinic_id' => 50, 'legal_entity_id' => $id, 'tax_type' => 'vat',
            'tax_number_encrypted' => Crypt::encryptString('001234'), 'valid_from' => '2100-01-01', 'valid_until' => '2100-12-31', 'created_at' => now()];
        $row = DB::table('legal_entity_tax_registrations')->where('id', $table->insertGetId($base));

        $migration = require database_path('migrations/clinics/2026_12_22_234000_protect_legal_entity_tax_registrations.php');
        $migration->down();
        $migration->up();
        $existing = $row->value('id');
        foreach ([
            fn () => DB::statement('INSERT OR REPLACE INTO legal_entity_tax_registrations (id,clinic_id,legal_entity_id,tax_type,tax_number_encrypted,valid_from,created_at) VALUES (?,?,?,?,?,?,?)',
                [$existing, 50, $id, 'other', $base['tax_number_encrypted'], '2020-01-01', now()]),
            fn () => $table->insert([...$base, 'clinic_id' => 51]),
            fn () => $table->insert([...$base, 'valid_from' => '2100-12-31', 'valid_until' => null]),
            fn () => $table->insert([...$base, 'tax_type' => 'other', 'valid_from' => '2100-02-30']),
            fn () => $row->update(['tax_type' => 'other']),
            fn () => $row->update(['valid_until' => null]),
            fn () => $row->delete(),
            fn () => DB::table('clinic_legal_entities')->where('id', $id)->update(['registration_status' => 'retired']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('legal_entity_tax_registrations', 1);
            }
        }
    }

    public function test_another_clinic_cannot_list_link_or_change_registrations(): void
    {
        $other = ClinicLegalEntity::findOrFail($this->entity(51));
        $foreign = LegalEntityTaxRegistration::factory()->forEntity($other)->create(['tax_type' => 'foreign_vat']);
        $local = $this->entity(50);
        $input = ['tax_type' => 'vat', 'valid_from' => '2025-01-01', 'tax_number' => 'Synthetic'];
        $this->actingAs($this->admin);
        $this->get(self::URL.'?clinic=51')->assertInertia(fn (Assert $page) => $page
            ->where('clinic.id', 50)->missing('clinics')->has('registrations.data', 0)
            ->has('eligibleEntities', 2)->where('clinicContext.taxRegistrations', true))
            ->assertDontSee('foreign_vat')->assertDontSee('Foreign Entity');
        $this->get('/clinic/51/legal-entity-tax-registrations')->assertForbidden();
        $this->postJson(self::URL.'/'.$other->id, $input)->assertNotFound();
        $this->postJson(self::URL.'/'.$local, $input + ['clinic_id' => 51, 'legal_entity_id' => $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['clinic_id', 'legal_entity_id']);
        $this->patchJson(self::URL."/$local/$foreign->id/close", ['valid_until' => '2026-01-01'])->assertNotFound();
        $this->patchJson("/clinic/51/legal-entity-tax-registrations/$other->id/$foreign->id/close", ['valid_until' => '2026-01-01'])->assertForbidden();
        $this->assertDatabaseCount('legal_entity_tax_registrations', 1);
        $this->assertNull($foreign->refresh()->valid_until);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'legal_entity_tax_registration']);
    }

    public function test_grants_are_separate_and_an_expired_membership_loses_access(): void
    {
        $entity = ClinicLegalEntity::findOrFail($this->entity(50));
        $row = LegalEntityTaxRegistration::factory()->forEntity($entity)->create();
        $url = self::URL.'/'.$entity->id;
        $close = "$url/$row->id/close";
        $this->actingAs($this->admin);
        $this->get('/platform/tenants/legal-entity-tax-registrations')->assertNotFound();
        $this->get(self::URL.'/export')->assertNotFound();
        $this->deleteJson("$url/$row->id")->assertNotFound();
        $revoke = fn ($permission) => DB::table('role_permissions')->where('permission_id',
            DB::table('permissions')->where('code', $permission)->value('id'))->delete();
        $revoke(Permission::CREATE_TAX_REGISTRATIONS_SCOPED);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities.create', false)->where('abilities.update', true)->has('eligibleEntities', 0));
        $this->postJson($url, [])->assertForbidden();
        $revoke(Permission::UPDATE_TAX_REGISTRATIONS_SCOPED);
        $this->patchJson($close, ['valid_until' => '2025-01-01'])->assertForbidden();
        $this->get(self::URL)->assertOk();
        DB::table('user_branch_memberships')->where('id', $this->membership)->update(['ends_at' => now()->subHour()]);
        $this->get(self::URL)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('registrations'));
        $this->assertNull($row->refresh()->valid_until);
    }

    public function test_explicit_view_is_required_even_with_both_write_grants(): void
    {
        $permission = Permission::where('code', Permission::VIEW_TAX_REGISTRATIONS_SCOPED)->sole();
        DB::table('role_permissions')->where('permission_id', $permission->id)->delete();
        $this->actingAs($this->admin)->get(self::URL)->assertForbidden();
        $entity = $this->entity(50);
        $this->postJson(self::URL.'/'.$entity, [])->assertForbidden();
        $this->expectException(HttpException::class);
        app(LegalEntityTaxRegistrationService::class)->create($this->admin, Clinic::findOrFail(50), $entity, []);
    }

    public function test_search_sort_pagination_and_status_only_use_safe_columns(): void
    {
        $entity = ClinicLegalEntity::findOrFail($this->entity(50));
        LegalEntityTaxRegistration::factory()->forEntity($entity)->count(11)->create();
        LegalEntityTaxRegistration::factory()->forEntity($entity)->create(['tax_type' => 'scheduled', 'valid_from' => '2100-01-01']);
        $this->actingAs($this->admin)->get(self::URL.'?q=example&status=effective&sort=tax_type&dir=asc&per_page=10&page=2')
            ->assertInertia(fn (Assert $page) => $page->has('registrations.data', 1)->where('registrations.total', 11)
                ->where('registrations.current_page', 2)->where('filters.sort', 'tax_type')
                ->missing('registrations.data.0.legal_entity.tax_identifier_encrypted'));
        $this->get(self::URL.'?sort=tax_number_encrypted&status=scheduled')
            ->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'valid_from')
                ->has('registrations.data', 1)->where('registrations.data.0.tax_type', 'scheduled'));
    }

    public function test_audit_failure_rolls_back_creation_and_both_secret_fields_are_never_flashed(): void
    {
        $entity = $this->entity(50);
        $clinic = Clinic::findOrFail(50);
        $input = ['tax_type' => 'vat', 'tax_number' => 'SYNTHETIC-only', 'valid_from' => '2020-01-01'];
        $this->actingAs($this->admin)->post(self::URL.'/'.$entity, $input + ['tax_number_encrypted' => 'unsafe'])
            ->assertSessionHasErrors('tax_number_encrypted')->assertSessionMissing('_old_input.tax_number')
            ->assertSessionMissing('_old_input.tax_number_encrypted');
        DB::unprepared("CREATE TRIGGER fail_registration_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'clinic.tax_registration_created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app(LegalEntityTaxRegistrationService::class)->create($this->admin, $clinic, $entity, $input);
            $this->fail('The service wrote without an audit.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('fixture audit failure', $error->getMessage());
        }
        $this->assertDatabaseCount('legal_entity_tax_registrations', 0);
    }

    private function entity(int $clinic, string $status = 'registered'): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => $clinic === 51 ? 'Foreign Entity' : 'Example Legal Entity',
            'registration_number' => '001234', 'registered_at' => '2020-01-01',
            'registration_status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
