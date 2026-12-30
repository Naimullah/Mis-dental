<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\Supplier;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\SupplierSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class SupplierTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/suppliers';

    private const DETAILS = [
        'legal_name' => 'Clinic Supplies', 'contact_name' => 'Test Contact',
        'phone_e164' => '+93700000000', 'email' => 'contact@example.test', 'country_code' => 'AF',
    ];

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ([Permission::VIEW_SUPPLIERS, Permission::CREATE_SUPPLIERS, Permission::UPDATE_SUPPLIERS] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            ]);
        }
    }

    private function createSupplier(): string
    {
        $this->post(self::URL, ['supplier_code' => ' demo ', ...self::DETAILS])->assertRedirect()->assertSessionHasNoErrors();

        return self::URL.'/'.Supplier::where('clinic_id', 50)->sole()->id;
    }

    public function test_create_update_and_contact_only_edits_are_audited_without_sensitive_data(): void
    {
        $url = $this->createSupplier();
        $this->assertDatabaseHas('suppliers', ['clinic_id' => 50, 'supplier_code' => 'DEMO', 'status' => 'active', ...self::DETAILS]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/suppliers/index')
            ->where('clinicContext.suppliers', true)->where('suppliers.data.0.email', self::DETAILS['email'])
            ->where('suppliers.data.0.phone_e164', self::DETAILS['phone_e164']));
        $this->put($url, [...self::DETAILS, 'legal_name' => 'Updated'])->assertSessionHasNoErrors();
        $this->put($url, [...self::DETAILS, 'legal_name' => 'Updated', 'email' => null])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('suppliers', ['legal_name' => 'Updated', 'email' => null]);
        $logs = AuditLog::where('entity_type', 'supplier')->get();
        $this->assertEqualsCanonicalizing(['clinic.supplier_created', 'clinic.supplier_updated', 'clinic.supplier_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $json = $logs->toJson().DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get()->toJson();
        $this->assertStringNotContainsString(self::DETAILS['email'], $json);
        $this->assertStringNotContainsString(self::DETAILS['phone_e164'], $json);
    }

    public function test_named_transitions_archive_and_restore(): void
    {
        $url = $this->createSupplier();
        $this->delete($url)->assertSessionHasErrors('status');
        $this->patch($url.'/activate')->assertSessionHasErrors('status');
        $this->patch($url.'/block')->assertSessionHasNoErrors();
        foreach (['block', 'activate', 'deactivate'] as $action) {
            $this->patch($url.'/'.$action)->assertSessionHasErrors('status');
        }
        $this->assertDatabaseHas('suppliers', ['status' => 'blocked']);
        $this->patch($url.'/unblock')->assertSessionHasNoErrors();
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->patch($url.'/unblock')->assertSessionHasErrors('status');
        $this->patch($url.'/block')->assertSessionHasErrors('status');
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted('suppliers', ['supplier_code' => 'DEMO']);
        $this->post(self::URL, ['supplier_code' => 'demo', ...self::DETAILS])->assertSessionHasErrors('supplier_code');
        $this->patch($url.'/activate')->assertNotFound();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 0));
        $this->get(self::URL.'?status=archived')->assertInertia(fn (Assert $page) => $page->where('suppliers.data.0.archived', true));
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => false]);
        $this->post($url.'/restore')->assertSessionHasErrors('country_code');
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => true]);
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('suppliers', ['status' => 'inactive', 'deleted_at' => null]);
        $this->patch($url.'/activate')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('suppliers', ['status' => 'active']);
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.supplier_'.$event,
            ['created', 'blocked', 'unblocked', 'deactivated', 'archived', 'restored', 'activated']),
            AuditLog::where('entity_type', 'supplier')->pluck('action')->all());
    }

    public function test_retention_protection_and_dependencies(): void
    {
        $url = $this->createSupplier();
        $id = Supplier::sole()->id;
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        config(['suppliers.held_ids' => [$id]]);
        $this->delete($url)->assertSessionHasErrors('status');
        config(['suppliers.held_ids' => [], 'suppliers.protected_codes.50' => ['DEMO']]);
        $this->delete($url)->assertSessionHasErrors('status');
        config(['suppliers.protected_codes.50' => []]);
        $this->patch($url.'/activate')->assertSessionHasNoErrors();
        PurchaseOrder::factory()->create([
            'clinic_id' => 50, 'supplier_id' => $id,
            'branch_id' => DB::table('clinic_branches')->where('clinic_id', 50)->value('id'),
        ]);
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasErrors('status');
        $this->assertDatabaseHas('suppliers', ['deleted_at' => null]);
    }

    public function test_permissions_and_clinic_isolation(): void
    {
        $this->ensureClinic(51);
        $other = Supplier::factory()->create(['clinic_id' => 51, 'supplier_code' => 'DEMO']);
        $url = self::URL.'/'.$other->id;
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 0));
        $this->get('/clinic/51/suppliers')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('suppliers'));
        $this->put($url, self::DETAILS)->assertNotFound();
        $this->patch($url.'/block')->assertNotFound();
        $this->delete($url)->assertNotFound();
        $other->status = 'inactive';
        $other->save();
        $other->delete();
        $this->post($url.'/restore')->assertNotFound();
        $mine = $this->createSupplier();
        foreach ([Permission::CREATE_SUPPLIERS, Permission::UPDATE_SUPPLIERS] as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 1)
            ->missing('suppliers.data.0.email')->missing('suppliers.data.0.phone_e164')->where('abilities.update', false));
        $this->post(self::URL, [])->assertForbidden();
        $this->put($mine, self::DETAILS)->assertForbidden();
        $this->patch($mine.'/block')->assertForbidden();
        $this->delete($mine)->assertForbidden();
        $this->post($mine.'/restore')->assertForbidden();
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_SUPPLIERS)->value('id'))->delete();
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
    }

    public function test_validation_and_no_sensitive_flash(): void
    {
        foreach (['supplier_code' => str_repeat('A', 41), 'legal_name' => '', 'contact_name' => "bad\u{202E}",
            'country_code' => 'ZZ', 'phone_e164' => '070', 'email' => 'invalid', 'clinic_id' => 51,
            'status' => 'blocked', 'payables' => 1, 'deleted_at' => now()->toDateString()] as $field => $value) {
            $this->post(self::URL, ['supplier_code' => 'X', ...self::DETAILS, $field => $value])
                ->assertSessionHasErrors($field)->assertSessionMissing('_old_input.email')->assertSessionMissing('_old_input.phone_e164');
        }
        $this->assertDatabaseCount('suppliers', 0);
        $this->put($this->createSupplier(), [...self::DETAILS, 'supplier_code' => 'NEW'])->assertSessionHasErrors('supplier_code');
    }

    public function test_search_sort_filter_and_pagination(): void
    {
        foreach (range(1, 26) as $i) {
            Supplier::factory()->create(['clinic_id' => 50, 'supplier_code' => sprintf('SUP-%02d', $i),
                'legal_name' => $i === 26 ? '100% supplies' : 'Dental', 'status' => $i === 26 ? 'blocked' : 'active']);
        }
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('suppliers.data', 1));
        $this->get(self::URL.'?sort=supplier_code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('suppliers.data.0.supplier_code', 'SUP-26'));
        foreach (['q=%25', 'q=sup-26', 'status=blocked'] as $filter) {
            $this->get(self::URL.'?'.$filter)->assertInertia(fn (Assert $page) => $page->where('suppliers.total', 1));
        }
    }

    public function test_database_guards_and_audit_rollback(): void
    {
        $this->createSupplier();
        $this->ensureClinic(51);
        foreach (['supplier_code' => 'X', 'clinic_id' => 51, 'status' => 'unknown', 'country_code' => 'ZZ', 'deleted_at' => now(), 'phone_e164' => 'abc', 'delete' => null] as $key => $value) {
            try {
                $key === 'delete' ? DB::table('suppliers')->delete() : DB::table('suppliers')->update([$key => $value]);
                $this->fail("Invalid write accepted for {$key}");
            } catch (QueryException) {
                $this->assertDatabaseCount('suppliers', 1);
            }
        }
        DB::unprepared("CREATE TRIGGER stop_supplier_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'supplier' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, ['supplier_code' => 'ROLLBACK', ...self::DETAILS])->assertServerError();
        $this->assertDatabaseMissing('suppliers', ['supplier_code' => 'ROLLBACK']);
    }

    public function test_cancelled_write_cannot_record_a_success(): void
    {
        Supplier::creating(fn () => false);
        $this->post(self::URL, ['supplier_code' => 'CANCEL', ...self::DETAILS])->assertServerError();
        $this->assertDatabaseCount('suppliers', 0);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'supplier']);
    }

    public function test_local_seeding_is_idempotent(): void
    {
        $this->seed(SupplierSeeder::class);
        $this->seed(SupplierSeeder::class);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseHas('audit_logs', ['clinic_id' => 50, 'action' => 'clinic.supplier_seeded']);
    }
}
