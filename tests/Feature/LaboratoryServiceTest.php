<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseItem;
use App\Models\Laboratory\LaboratoryService;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\DentalLaboratorySeeder;
use Database\Seeders\Laboratory\LaboratoryServiceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 147: the laboratory service catalog. */
final class LaboratoryServiceTest extends TestCase
{
    use BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private const URL = '/clinic/50/laboratory-services';

    private User $actor;

    private DentalLaboratory $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ([Permission::VIEW_LABORATORY_SERVICES, Permission::CREATE_LABORATORY_SERVICES, Permission::UPDATE_LABORATORY_SERVICES] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            ]);
        }
        foreach (['AFN' => 2, 'KWD' => 3, 'JPY' => 0, 'PKR' => 2] as $code => $decimals) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'minor_units' => $decimals, 'is_active' => true]);
            DB::table('currencies')->where('code', $code)->update(['minor_units' => $decimals, 'is_active' => $code !== 'PKR']);
        }
        $this->lab = DentalLaboratory::factory()->create(['clinic_id' => 50]);
    }

    /** @return array<string, mixed> */
    private function input(array $change = []): array
    {
        return $change + ['code' => 'CROWN', 'laboratory_id' => $this->lab->id, 'name' => 'Zirconia crown',
            'default_price' => '1500.50', 'currency_code' => 'AFN'];
    }

    /** A real case line (table 149) that uses the service. */
    private function lineFor(int $service): void
    {
        $f = $this->fixture(50, branchCode: 'LABLINE');
        $case = LaboratoryCase::factory()->create(['clinic_id' => 50, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'laboratory_id' => $this->lab->id]);
        LaboratoryCaseItem::factory()->create(['clinic_id' => 50, 'case_id' => $case->id, 'lab_service_id' => $service]);
    }

    private function createService(): string
    {
        $this->post(self::URL, $this->input(['code' => ' crown ']))->assertRedirect()->assertSessionHasNoErrors();

        return self::URL.'/'.LaboratoryService::where('clinic_id', 50)->sole()->id;
    }

    /** @return array<string, mixed> */
    private function changes(array $change = []): array
    {
        return $change + ['name' => 'Zirconia crown', 'default_price' => '1500.50', 'currency_code' => 'AFN'];
    }

    public function test_create_and_update_are_audited_with_the_old_and_new_price(): void
    {
        $url = $this->createService();
        $this->assertDatabaseHas('laboratory_service_catalog', ['clinic_id' => 50, 'code' => 'CROWN', 'currency_code' => 'AFN', 'is_active' => true]);
        $this->assertSame('1500.5000', LaboratoryService::sole()->default_price);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/laboratory-services/index')
            ->where('clinicContext.laboratoryServices', true)->where('services.data.0.default_price', '1500.5000'));
        $this->put($url, $this->changes(['default_price' => '1600']))->assertSessionHasNoErrors();
        $this->put($url, $this->changes(['default_price' => '1600.00']))->assertSessionHasNoErrors();

        $logs = AuditLog::where('entity_type', 'laboratory_service')->orderBy('id')->get();
        $this->assertSame(['clinic.laboratory_service_created', 'clinic.laboratory_service_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $change = DB::table('audit_log_changes')->where('audit_log_id', $logs[1]->id)->get()->toJson();
        $this->assertStringContainsString('1500.5000', $change);
        $this->assertStringContainsString('1600.0000', $change);
    }

    public function test_a_price_follows_the_decimals_of_its_currency_and_is_never_rounded(): void
    {
        foreach ([['AFN', '10.125'], ['JPY', '10.5'], ['KWD', '10.1234']] as [$currency, $price]) {
            $this->post(self::URL, $this->input(['currency_code' => $currency, 'default_price' => $price]))->assertSessionHasErrors('default_price');
        }
        foreach (['-1', '1e3', '123456789012', ''] as $price) {
            $this->post(self::URL, $this->input(['default_price' => $price]))->assertSessionHasErrors('default_price');
        }
        $this->post(self::URL, $this->input(['currency_code' => 'PKR']))->assertSessionHasErrors('currency_code');
        $this->assertDatabaseCount('laboratory_service_catalog', 0);

        $this->post(self::URL, $this->input(['code' => 'A', 'currency_code' => 'KWD', 'default_price' => '10.125']))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['code' => 'B', 'currency_code' => 'JPY', 'default_price' => '10.00']))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['code' => 'C', 'default_price' => '0']))->assertSessionHasNoErrors();
        // Moving to a currency with fewer decimals is refused rather than rounded.
        $id = LaboratoryService::where('code', 'A')->value('id');
        $this->put(self::URL."/$id", $this->changes(['default_price' => '10.125']))->assertSessionHasErrors('default_price');
    }

    public function test_only_an_active_laboratory_of_the_same_clinic_takes_a_new_service(): void
    {
        $this->ensureClinic(51);
        $other = DentalLaboratory::factory()->create(['clinic_id' => 51]);
        $closed = DentalLaboratory::factory()->create(['clinic_id' => 50, 'status' => 'inactive']);
        foreach ([$other->id, $closed->id, 9999] as $id) {
            $this->post(self::URL, $this->input(['laboratory_id' => $id]))->assertSessionHasErrors('laboratory_id');
        }
        $url = $this->createService();
        DB::table('dental_laboratories')->where('id', $this->lab->id)->update(['status' => 'inactive']);
        $this->put($url, $this->changes(['name' => 'Still editable']))->assertSessionHasNoErrors();
        $this->put($url, $this->changes(['laboratory_id' => $closed->id]))->assertSessionHasErrors('laboratory_id');
        try {
            DB::table('laboratory_service_catalog')->insert(['clinic_id' => 50, 'laboratory_id' => $other->id, 'code' => 'RAW', 'name' => 'Raw', 'default_price' => 1, 'currency_code' => 'AFN']);
            $this->fail('Another clinic\'s laboratory was accepted.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('laboratory_service_catalog', ['code' => 'RAW']);
        }
    }

    public function test_state_changes_archive_restore_and_the_laboratory_stays_referenced(): void
    {
        $url = $this->createService();
        $this->delete($url)->assertSessionHasErrors('status');
        $this->patch($url.'/activate')->assertSessionHasErrors('status');
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted('laboratory_service_catalog', ['code' => 'CROWN']);
        $this->post(self::URL, $this->input(['code' => 'crown']))->assertSessionHasErrors('code');
        $this->put($url, $this->changes())->assertNotFound();
        DB::table('currencies')->where('code', 'AFN')->update(['is_active' => false]);
        $this->post($url.'/restore')->assertSessionHasErrors('status');
        DB::table('currencies')->where('code', 'AFN')->update(['is_active' => true]);
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('laboratory_service_catalog', ['is_active' => false, 'deleted_at' => null]);
        $this->patch($url.'/activate')->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.laboratory_service_'.$event,
            ['created', 'deactivated', 'archived', 'restored', 'activated']),
            AuditLog::where('entity_type', 'laboratory_service')->pluck('action')->all());
    }

    public function test_retention_and_later_use_block_archiving(): void
    {
        $url = $this->createService();
        $id = LaboratoryService::sole()->id;
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        config(['laboratory_services.held_ids' => [$id]]);
        $this->delete($url)->assertSessionHasErrors('status');
        config(['laboratory_services.held_ids' => [], 'laboratory_services.protected_codes.50' => ['CROWN']]);
        $this->delete($url)->assertSessionHasErrors('status');
        config(['laboratory_services.protected_codes.50' => []]);
        $this->lineFor($id);
        $this->delete($url)->assertSessionHasErrors('status');
        $this->assertDatabaseHas('laboratory_service_catalog', ['deleted_at' => null]);
    }

    public function test_permissions_and_clinic_isolation(): void
    {
        $this->ensureClinic(51);
        $otherLab = DentalLaboratory::factory()->create(['clinic_id' => 51]);
        $other = LaboratoryService::factory()->create(['clinic_id' => 51, 'laboratory_id' => $otherLab->id, 'code' => 'CROWN']);
        $url = self::URL.'/'.$other->id;
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('services.total', 0)
            ->where('laboratories', fn ($rows) => collect($rows)->pluck('id')->all() === [$this->lab->id]));
        $this->get('/clinic/51/laboratory-services')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('services'));
        $this->put($url, $this->changes())->assertNotFound();
        $this->patch($url.'/deactivate')->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($url.'/restore')->assertNotFound();
        $this->assertDatabaseHas('laboratory_service_catalog', ['id' => $other->id, 'is_active' => true, 'deleted_at' => null]);

        $mine = $this->createService();
        foreach ([Permission::CREATE_LABORATORY_SERVICES, Permission::UPDATE_LABORATORY_SERVICES] as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('services.total', 1)->where('abilities.update', false));
        $this->post(self::URL, [])->assertForbidden();
        $this->put($mine, $this->changes())->assertForbidden();
        $this->patch($mine.'/deactivate')->assertForbidden();
        $this->delete($mine)->assertForbidden();
        $this->post($mine.'/restore')->assertForbidden();
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_LABORATORY_SERVICES)->value('id'))->delete();
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
    }

    public function test_search_sort_filter_and_pagination(): void
    {
        foreach (range(1, 26) as $i) {
            LaboratoryService::factory()->create(['clinic_id' => 50, 'laboratory_id' => $this->lab->id, 'code' => sprintf('S-%02d', $i),
                'name' => $i === 26 ? '100% crown' : 'Bridge', 'default_price' => (string) $i, 'is_active' => $i !== 26]);
        }
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('services.data', 1));
        $this->get(self::URL.'?sort=default_price&dir=desc')->assertInertia(fn (Assert $page) => $page->where('services.data.0.code', 'S-26'));
        foreach (['q=%25' => 1, 'q=s-26' => 1, 'status=inactive' => 1, 'currency=AFN' => 26, 'currency=KWD' => 0, 'laboratory=999' => 0] as $filter => $total) {
            $this->get(self::URL.'?'.$filter)->assertInertia(fn (Assert $page) => $page->where('services.total', $total));
        }
    }

    public function test_database_guards_and_audit_rollback(): void
    {
        $this->createService();
        $this->ensureClinic(51);
        $row = (array) DB::table('laboratory_service_catalog')->first();
        foreach (['code' => 'X', 'clinic_id' => 51, 'laboratory_id' => 9999, 'default_price' => -1, 'currency_code' => 'ZZZ', 'is_active' => 2, 'deleted_at' => now()] as $column => $value) {
            $this->assertRefused(fn () => DB::table('laboratory_service_catalog')->update([$column => $value]));
        }
        $this->assertRefused(fn () => DB::table('laboratory_service_catalog')->update(['default_price' => 'abc']));
        $this->assertRefused(fn () => DB::table('laboratory_service_catalog')->update(['is_active' => false, 'name' => 'Changed with the state']));
        $this->assertRefused(fn () => DB::table('laboratory_service_catalog')->delete());
        $this->assertRefused(fn () => DB::statement('INSERT OR REPLACE INTO laboratory_service_catalog (id, clinic_id, laboratory_id, code, name, default_price, currency_code) VALUES (?, 50, ?, ?, ?, 1, ?)',
            [$row['id'], $this->lab->id, 'OTHER', 'Replaced', 'AFN']));
        $this->assertEquals($row, (array) DB::table('laboratory_service_catalog')->first());

        DB::unprepared("CREATE TRIGGER stop_service_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'laboratory_service' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, $this->input(['code' => 'ROLLBACK']))->assertServerError();
        $this->assertDatabaseMissing('laboratory_service_catalog', ['code' => 'ROLLBACK']);
    }

    public function test_local_seeding_is_idempotent(): void
    {
        $this->seed(DentalLaboratorySeeder::class);
        $this->seed(LaboratoryServiceSeeder::class);
        $this->seed(LaboratoryServiceSeeder::class);
        $this->assertDatabaseCount('laboratory_service_catalog', 1);
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted an invalid write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
