<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicService;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 27: audit values without secrets, the identifier flag, tenant isolation and access. */
class ClinicLegalEntityAuditTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-legal-entities';

    private const SECRET = 'SYNTH-TAX-SECRET-7731';

    private const DETAILS = [
        'country_code' => 'AF', 'legal_name' => 'Audit Dental Ltd',
        'registration_number' => '000789', 'registered_at' => '2026-05-04',
    ];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
    }

    public function test_every_event_records_values_and_only_the_state_of_the_tax_identifier(): void
    {
        $this->post(self::URL.'/50', [...self::DETAILS, 'tax_identifier' => self::SECRET])->assertSessionHasNoErrors();
        $entity = ClinicLegalEntity::sole();
        $item = self::URL.'/50/'.$entity->id;

        $this->assertEquals([
            'country_code' => [null, 'AF'], 'legal_name' => [null, 'Audit Dental Ltd'], 'registration_number' => [null, '000789'],
            'registered_at' => [null, '2026-05-04'], 'registration_status' => [null, 'draft'], 'tax_identifier' => ['none', 'set'],
        ], $this->changes('created'));

        $this->put($item, [...self::DETAILS, 'legal_name' => 'Audit Dental Clinic Ltd'])->assertSessionHasNoErrors();
        $this->assertEquals(['legal_name' => ['Audit Dental Ltd', 'Audit Dental Clinic Ltd']], $this->changes('updated'));

        $this->put($item, [...self::DETAILS, 'legal_name' => 'Audit Dental Clinic Ltd', 'tax_identifier' => 'SYNTH-TAX-OTHER-1'])->assertSessionHasNoErrors();
        $this->assertEquals(['tax_identifier' => ['on_file', 'changed']], $this->changes('updated', 1));
        $this->put($item, [...self::DETAILS, 'legal_name' => 'Audit Dental Clinic Ltd', 'tax_identifier' => 'SYNTH-TAX-OTHER-1'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->events('updated')->count(), 'Sending the same identifier again changes nothing and writes nothing.');
        $this->put($item, [...self::DETAILS, 'legal_name' => 'Audit Dental Clinic Ltd', 'tax_identifier' => null])->assertSessionHasNoErrors();
        $this->assertEquals(['tax_identifier' => ['on_file', 'cleared']], $this->changes('updated', 2));

        $this->patch($item.'/register')->assertSessionHasNoErrors();
        $this->assertEquals(['registration_status' => ['draft', 'registered']], $this->changes('registered'));
        $this->patch($item.'/retire')->assertSessionHasNoErrors();
        $this->assertEquals(['registration_status' => ['registered', 'retired']], $this->changes('retired'));

        // Signed, and no secret anywhere in the audit records, in the lists of values, or in the list response.
        $audit = app(AuditTrail::class);
        foreach (AuditLog::query()->where('entity_type', 'clinic_legal_entity')->get() as $event) {
            $this->assertTrue($audit->verify($event));
        }
        foreach (DB::table('audit_log_changes')->get() as $row) {
            $this->assertTrue($audit->verifyChange([
                'audit_log_id' => $row->audit_log_id, 'field' => $row->field, 'old_value' => $row->old_value,
                'new_value' => $row->new_value, 'integrity_hash' => $row->integrity_hash,
            ]));
        }
        foreach ([self::SECRET, 'SYNTH-TAX-OTHER-1'] as $secret) {
            $this->assertStringNotContainsString($secret, DB::table('audit_logs')->get()->toJson());
            $this->assertStringNotContainsString($secret, DB::table('audit_log_changes')->get()->toJson());
        }
    }

    public function test_a_failed_audit_detail_undoes_the_write(): void
    {
        DB::unprepared("CREATE TRIGGER fixture_refuse_entity_detail BEFORE INSERT ON audit_log_changes WHEN NEW.field = 'legal_name' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->postJson(self::URL.'/50', self::DETAILS)->assertServerError();
        } finally {
            DB::unprepared('DROP TRIGGER fixture_refuse_entity_detail');
        }

        $this->assertSame(0, ClinicLegalEntity::query()->count());
        $this->assertSame(0, $this->events('created')->count());
    }

    public function test_the_list_only_says_whether_an_identifier_is_on_file(): void
    {
        ClinicLegalEntity::factory()->forClinic(50)->withTaxIdentifier(self::SECRET)->state(['legal_name' => 'With Tax Ltd'])->create();
        ClinicLegalEntity::factory()->forClinic(50)->state(['legal_name' => 'Without Tax Ltd'])->create();

        $response = $this->get(self::URL.'?sort=legal_name&dir=desc');
        $response->assertInertia(fn (Assert $page) => $page->component('platform/tenants/clinic-legal-entities/index')
            ->has('entities.data', 2)
            ->where('entities.data.0.legal_name', 'Without Tax Ltd')->where('entities.data.0.has_tax_identifier', false)
            ->where('entities.data.1.legal_name', 'With Tax Ltd')->where('entities.data.1.has_tax_identifier', true)
            ->missing('entities.data.1.tax_identifier_encrypted')->missing('entities.data.1.tax_identifier'));
        $response->assertDontSee(self::SECRET);
        $this->get(self::URL.'?q='.self::SECRET)->assertInertia(fn (Assert $page) => $page->has('entities.data', 0));
        $this->getJson(self::URL)->assertDontSee(self::SECRET)->assertDontSee('tax_identifier_encrypted');
    }

    public function test_another_clinic_and_unprivileged_users_cannot_read_or_change_entities(): void
    {
        $mine = ClinicLegalEntity::factory()->forClinic(50)->create();
        $theirs = ClinicLegalEntity::factory()->forClinic(51)->withTaxIdentifier(self::SECRET)->create();

        // A wrong clinic in the path finds nothing and changes nothing.
        $this->putJson(self::URL.'/50/'.$theirs->id, self::DETAILS)->assertNotFound();
        $this->patchJson(self::URL.'/50/'.$theirs->id.'/register')->assertNotFound();
        $this->patchJson(self::URL.'/50/'.$theirs->id.'/retire')->assertNotFound();
        $this->assertSame('Draft', $theirs->fresh()->registration_status->label());
        $this->assertSame(self::SECRET, $theirs->fresh()->tax_identifier_encrypted);

        // A clinic-scope user and a platform user without the permissions are turned away from every route.
        foreach ([
            User::factory()->create(['scope' => 'clinic']),
            User::factory()->create(['scope' => 'platform']),
        ] as $outsider) {
            $this->actingAs($outsider);
            $this->getJson(self::URL)->assertForbidden();
            $this->postJson(self::URL.'/50', self::DETAILS)->assertForbidden();
            $this->putJson(self::URL.'/50/'.$mine->id, self::DETAILS)->assertForbidden();
            $this->patchJson(self::URL.'/50/'.$mine->id.'/register')->assertForbidden();
            $this->patchJson(self::URL.'/50/'.$mine->id.'/retire')->assertForbidden();
        }
        $this->assertSame(2, ClinicLegalEntity::query()->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'clinic.legal_entity_%')->count());
    }

    public function test_viewing_does_not_allow_changing_and_a_closed_clinic_refuses_changes(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $reader = User::factory()->create(['scope' => 'platform']);
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'legal_reader', 'name' => 'Legal reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => (int) DB::table('permissions')->where('code', Permission::VIEW_CLINIC_LEGAL_ENTITIES)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $reader->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now()]);
        $entity = ClinicLegalEntity::factory()->forClinic(50)->create();

        $this->actingAs($reader)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->putJson(self::URL.'/50/'.$entity->id, self::DETAILS)->assertForbidden();
        $this->postJson(self::URL.'/50', self::DETAILS)->assertForbidden();

        $this->actingAs($this->owner);
        app(ClinicService::class)->close($this->owner, 50);
        $this->putJson(self::URL.'/50/'.$entity->id, self::DETAILS)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson(self::URL.'/50', self::DETAILS)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertNotSame(self::DETAILS['legal_name'], $entity->fresh()->legal_name);
    }

    public function test_no_route_exports_or_deletes_legal_entities(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_contains($route->uri(), 'clinic-legal-entities')) {
                $this->assertStringNotContainsString('export', $route->uri());
                $this->assertNotContains('DELETE', $route->methods());
            }
        }
        $this->delete(self::URL.'/50/1')->assertStatus(405);
    }

    /** @return Collection<int, \stdClass> */
    private function events(string $action): Collection
    {
        return DB::table('audit_logs')->where('action', 'clinic.legal_entity_'.$action)->orderBy('occurred_at')->orderBy('id')->get();
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    private function changes(string $action, int $index = 0): array
    {
        $event = $this->events($action)[$index];

        return DB::table('audit_log_changes')->where('audit_log_id', $event->id)->get()
            ->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all();
    }
}
