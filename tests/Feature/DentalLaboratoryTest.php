<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\Supplier;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\DentalLaboratorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 146: a clinic's dental laboratories. */
final class DentalLaboratoryTest extends TestCase
{
    use BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private const URL = '/clinic/50/dental-laboratories';

    private const DETAILS = [
        'name' => 'Smile Lab', 'contact_name' => 'Test Contact', 'phone_e164' => '+93700000000',
        'email' => 'lab@example.test', 'country_code' => 'AF', 'supplier_id' => null,
        'address_text' => "Street 1\nKabul", 'notes' => 'Private note',
    ];

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ([Permission::VIEW_DENTAL_LABORATORIES, Permission::CREATE_DENTAL_LABORATORIES, Permission::UPDATE_DENTAL_LABORATORIES] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            ]);
        }
    }

    private function createLaboratory(): string
    {
        $this->post(self::URL, ['code' => ' demo ', ...self::DETAILS])->assertRedirect()->assertSessionHasNoErrors();

        return self::URL.'/'.DentalLaboratory::where('clinic_id', 50)->sole()->id;
    }

    public function test_create_and_update_are_audited_without_typed_values(): void
    {
        $url = $this->createLaboratory();
        $this->assertDatabaseHas('dental_laboratories', ['clinic_id' => 50, 'code' => 'DEMO', 'status' => 'active', 'name' => 'Smile Lab', 'address_text' => "Street 1\nKabul"]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/dental-laboratories/index')
            ->where('clinicContext.dentalLaboratories', true)->where('laboratories.data.0.email', self::DETAILS['email']));
        $this->put($url, [...self::DETAILS, 'name' => 'Updated'])->assertSessionHasNoErrors();
        $this->put($url, [...self::DETAILS, 'name' => 'Updated'])->assertSessionHasNoErrors();

        $logs = AuditLog::where('entity_type', 'dental_laboratory')->get();
        $this->assertEqualsCanonicalizing(['clinic.dental_laboratory_created', 'clinic.dental_laboratory_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $json = $logs->toJson().DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get()->toJson();
        foreach (['email', 'phone_e164', 'notes', 'contact_name'] as $field) {
            $this->assertStringNotContainsString(self::DETAILS[$field], $json);
        }
    }

    public function test_named_state_changes_archive_and_restore(): void
    {
        $url = $this->createLaboratory();
        $this->delete($url)->assertSessionHasErrors('status');
        $this->patch($url.'/activate')->assertSessionHasErrors('status');
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->patch($url.'/deactivate')->assertSessionHasErrors('status');
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted('dental_laboratories', ['code' => 'DEMO']);
        $this->post(self::URL, ['code' => 'demo', ...self::DETAILS])->assertSessionHasErrors('code');
        $this->patch($url.'/activate')->assertNotFound();
        $this->put($url, self::DETAILS)->assertNotFound();
        $this->get(self::URL.'?status=archived')->assertInertia(fn (Assert $page) => $page->where('laboratories.data.0.archived', true));

        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => false]);
        $this->post($url.'/restore')->assertSessionHasErrors('country_code');
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => true]);
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('dental_laboratories', ['status' => 'inactive', 'deleted_at' => null]);
        $this->patch($url.'/activate')->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.dental_laboratory_'.$event,
            ['created', 'deactivated', 'archived', 'restored', 'activated']),
            AuditLog::where('entity_type', 'dental_laboratory')->pluck('action')->all());
    }

    public function test_only_an_active_supplier_of_the_same_clinic_can_be_chosen(): void
    {
        $this->ensureClinic(51);
        $mine = Supplier::factory()->create(['clinic_id' => 50]);
        $blocked = Supplier::factory()->create(['clinic_id' => 50]);
        DB::table('suppliers')->where('id', $blocked->id)->update(['status' => 'blocked']);
        $other = Supplier::factory()->create(['clinic_id' => 51]);
        foreach ([$blocked->id, $other->id, 9999] as $id) {
            $this->post(self::URL, ['code' => 'X', ...self::DETAILS, 'supplier_id' => $id])->assertSessionHasErrors('supplier_id');
        }
        $this->assertDatabaseCount('dental_laboratories', 0);

        $this->post(self::URL, ['code' => 'X', ...self::DETAILS, 'supplier_id' => $mine->id])->assertSessionHasNoErrors();
        $url = self::URL.'/'.DentalLaboratory::sole()->id;
        // A supplier blocked later stays, and the page still names it.
        DB::table('suppliers')->where('id', $mine->id)->update(['status' => 'blocked']);
        $this->put($url, [...self::DETAILS, 'name' => 'Kept', 'supplier_id' => $mine->id])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('suppliers', fn ($rows) => collect($rows)
            ->pluck('selectable', 'id')->all() === [$mine->id => false]));

        try {
            DB::table('dental_laboratories')->update(['supplier_id' => $other->id]);
            $this->fail('Another clinic\'s supplier was accepted.');
        } catch (QueryException) {
            $this->assertDatabaseHas('dental_laboratories', ['supplier_id' => $mine->id]);
        }
    }

    public function test_retention_and_later_use_block_archiving(): void
    {
        $url = $this->createLaboratory();
        $id = DentalLaboratory::sole()->id;
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        config(['dental_laboratories.held_ids' => [$id]]);
        $this->delete($url)->assertSessionHasErrors('status');
        config(['dental_laboratories.held_ids' => [], 'dental_laboratories.protected_codes.50' => ['DEMO']]);
        $this->delete($url)->assertSessionHasErrors('status');
        config(['dental_laboratories.protected_codes.50' => []]);
        // A case of table 148 keeps its laboratory.
        $this->caseFor($id);
        $this->delete($url)->assertSessionHasErrors('status');
        $this->assertDatabaseHas('dental_laboratories', ['deleted_at' => null]);
    }

    private function caseFor(int $laboratory): void
    {
        $f = $this->fixture(50, branchCode: 'LABCASE');
        LaboratoryCase::factory()->create(['clinic_id' => 50, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'laboratory_id' => $laboratory]);
    }

    public function test_permissions_and_clinic_isolation(): void
    {
        $this->ensureClinic(51);
        $other = DentalLaboratory::factory()->create(['clinic_id' => 51, 'code' => 'DEMO']);
        $url = self::URL.'/'.$other->id;
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('laboratories.total', 0));
        $this->get('/clinic/51/dental-laboratories')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('laboratories'));
        $this->put($url, self::DETAILS)->assertNotFound();
        $this->patch($url.'/deactivate')->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($url.'/restore')->assertNotFound();
        $this->assertDatabaseHas('dental_laboratories', ['id' => $other->id, 'status' => 'active', 'deleted_at' => null]);

        $mine = $this->createLaboratory();
        foreach ([Permission::CREATE_DENTAL_LABORATORIES, Permission::UPDATE_DENTAL_LABORATORIES] as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('laboratories.total', 1)
            ->missing('laboratories.data.0.email')->missing('laboratories.data.0.phone_e164')->where('abilities.update', false));
        $this->post(self::URL, [])->assertForbidden();
        $this->put($mine, self::DETAILS)->assertForbidden();
        $this->patch($mine.'/deactivate')->assertForbidden();
        $this->delete($mine)->assertForbidden();
        $this->post($mine.'/restore')->assertForbidden();
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_DENTAL_LABORATORIES)->value('id'))->delete();
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
    }

    public function test_validation_and_no_contact_values_in_the_flash(): void
    {
        foreach (['code' => str_repeat('A', 41), 'name' => '', 'contact_name' => "bad\u{202E}", 'country_code' => 'ZZ',
            'phone_e164' => '070', 'email' => 'invalid', 'address_text' => str_repeat('a', 501), 'notes' => "bad\x07",
            'clinic_id' => 51, 'status' => 'inactive', 'deleted_at' => '2026-01-01', 'created_at' => '2026-01-01'] as $field => $value) {
            $this->post(self::URL, ['code' => 'X', ...self::DETAILS, $field => $value])
                ->assertSessionHasErrors($field)->assertSessionMissing('_old_input.email')->assertSessionMissing('_old_input.phone_e164');
        }
        $this->assertDatabaseCount('dental_laboratories', 0);
        $this->put($this->createLaboratory(), [...self::DETAILS, 'code' => 'NEW'])->assertSessionHasErrors('code');
    }

    public function test_search_sort_filter_and_pagination(): void
    {
        foreach (range(1, 26) as $i) {
            DentalLaboratory::factory()->create(['clinic_id' => 50, 'code' => sprintf('LAB-%02d', $i),
                'name' => $i === 26 ? '100% lab' : 'Dental', 'status' => $i === 26 ? 'inactive' : 'active']);
        }
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('laboratories.data', 1));
        $this->get(self::URL.'?sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('laboratories.data.0.code', 'LAB-26'));
        foreach (['q=%25' => 1, 'q=lab-26' => 1, 'status=inactive' => 1, 'country=AF' => 26, 'supplier=999' => 0] as $filter => $total) {
            $this->get(self::URL.'?'.$filter)->assertInertia(fn (Assert $page) => $page->where('laboratories.total', $total));
        }
    }

    public function test_database_guards_and_audit_rollback(): void
    {
        $this->createLaboratory();
        $this->ensureClinic(51);
        $row = (array) DB::table('dental_laboratories')->first();
        foreach (['code' => 'X', 'clinic_id' => 51, 'status' => 'blocked', 'country_code' => 'ZZ', 'deleted_at' => now(),
            'phone_e164' => 'abc', 'created_at' => '2020-01-01 00:00:00', 'delete' => null, 'replace' => null] as $key => $value) {
            try {
                match ($key) {
                    'delete' => DB::table('dental_laboratories')->delete(),
                    'replace' => DB::statement('INSERT OR REPLACE INTO dental_laboratories (id, clinic_id, code, name, country_code, created_at) VALUES (?, 50, ?, ?, ?, ?)',
                        [$row['id'], 'OTHER', 'Replaced', 'AF', $row['created_at']]),
                    default => DB::table('dental_laboratories')->update([$key => $value]),
                };
                $this->fail("Invalid write accepted for {$key}");
            } catch (QueryException) {
                $this->assertEquals($row, (array) DB::table('dental_laboratories')->first());
            }
        }
        try {
            DB::table('dental_laboratories')->update(['status' => 'inactive', 'name' => 'Changed with the state']);
            $this->fail('A state change altered another column.');
        } catch (QueryException) {
            $this->assertDatabaseHas('dental_laboratories', ['name' => 'Smile Lab']);
        }
        DB::unprepared("CREATE TRIGGER stop_laboratory_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'dental_laboratory' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, ['code' => 'ROLLBACK', ...self::DETAILS])->assertServerError();
        $this->assertDatabaseMissing('dental_laboratories', ['code' => 'ROLLBACK']);
    }

    public function test_local_seeding_is_idempotent(): void
    {
        $this->seed(DentalLaboratorySeeder::class);
        $this->seed(DentalLaboratorySeeder::class);
        $this->assertDatabaseCount('dental_laboratories', 1);
        $this->assertDatabaseHas('audit_logs', ['clinic_id' => 50, 'action' => 'clinic.dental_laboratory_seeded']);
    }
}
