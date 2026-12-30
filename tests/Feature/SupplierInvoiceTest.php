<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\SupplierInvoice;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\SupplierInvoiceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** Table 165: bills from a clinic's suppliers. */
final class SupplierInvoiceTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/supplier-invoices';

    private User $actor;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->grant(Permission::VIEW_SUPPLIER_INVOICES, Permission::CREATE_SUPPLIER_INVOICES, Permission::UPDATE_SUPPLIER_INVOICES,
            Permission::APPROVE_SUPPLIER_INVOICES, Permission::VOID_SUPPLIER_INVOICES);
        foreach (['AFN' => 2, 'JPY' => 0] as $code => $units) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $units, 'is_active' => true]);
        }
        $this->supplier = Supplier::factory()->create(['clinic_id' => 50])->id;
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function bill(array $over = []): array
    {
        return ['supplier_id' => $this->supplier, 'supplier_invoice_no' => 'INV-001', 'invoice_date' => '2026-01-15',
            'currency_code' => 'AFN', 'total_amount' => '1500.25', ...$over];
    }

    /** @param array<string, mixed> $over */
    private function createInvoice(array $over = []): string
    {
        $this->post(self::URL, $this->bill($over))->assertRedirect()->assertSessionHasNoErrors();

        return self::URL.'/'.SupplierInvoice::where('clinic_id', 50)->max('id');
    }

    public function test_create_edit_and_void_are_named_audited_steps(): void
    {
        $url = $this->createInvoice(['supplier_invoice_no' => '  TYPED-77 ']);
        $this->assertDatabaseHas('supplier_invoices', ['clinic_id' => 50, 'supplier_invoice_no' => 'TYPED-77', 'status' => 'draft',
            'created_by' => $this->actor->id, 'approved_by' => null]);
        $this->put($url, $this->bill(['supplier_invoice_no' => 'TYPED-77', 'total_amount' => '1600']))->assertSessionHasNoErrors();
        $this->put($url, $this->bill(['supplier_invoice_no' => 'TYPED-77', 'total_amount' => '1600']))->assertSessionHasNoErrors();
        // Invoice lines do not exist yet, so nothing can be approved.
        $this->patch($url.'/approve')->assertSessionHasErrors('invoice');
        $this->patch($url.'/void')->assertSessionHasErrors('reason');
        $this->patch($url.'/void', ['reason' => 'Entered twice'])->assertSessionHasNoErrors();
        $this->patch($url.'/void', ['reason' => 'Again'])->assertSessionHasErrors('invoice');
        $this->patch($url.'/approve')->assertSessionHasErrors('invoice');
        $this->put($url, $this->bill(['total_amount' => '1']))->assertSessionHasErrors('invoice');
        $this->delete($url)->assertMethodNotAllowed();
        $this->assertDatabaseHas('supplier_invoices', ['status' => 'void', 'approved_by' => null]);

        $logs = AuditLog::where('entity_type', 'supplier_invoice')->get();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.supplier_invoice_'.$event,
            ['created', 'updated', 'voided']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $changes = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        $this->assertContains('Entered twice', $changes->where('field', 'reason')->pluck('new_value')->all());
        $this->assertSame(['changed'], $changes->where('field', 'supplier_invoice_no')->pluck('new_value')->unique()->values()->all());
    }

    public function test_linking_another_clinics_or_an_archived_supplier_is_rejected(): void
    {
        $this->ensureClinic(51);
        $other = Supplier::factory()->create(['clinic_id' => 51])->id;
        $archived = Supplier::factory()->create(['clinic_id' => 50]);
        DB::table('suppliers')->where('id', $archived->id)->update(['status' => 'inactive']);
        $archived->delete();
        foreach ([$other, $archived->id, 9999] as $id) {
            $this->post(self::URL, $this->bill(['supplier_id' => $id]))->assertSessionHasErrors('supplier_id');
        }
        $this->post(self::URL, $this->bill(['supplier_id' => null]))->assertSessionHasErrors('supplier_id');
        foreach (['clinic_id' => 51, 'status' => 'approved', 'approved_by' => 1] as $field => $value) {
            $this->post(self::URL, $this->bill([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->assertDatabaseCount('supplier_invoices', 0);
    }

    public function test_the_number_is_unique_per_supplier_until_the_invoice_is_void(): void
    {
        $url = $this->createInvoice();
        $this->post(self::URL, $this->bill())->assertSessionHasErrors('supplier_invoice_no');
        $second = Supplier::factory()->create(['clinic_id' => 50])->id;
        $this->createInvoice(['supplier_id' => $second]);
        $this->createInvoice(['supplier_invoice_no' => 'INV-002']);
        $this->put(self::URL.'/'.SupplierInvoice::where('supplier_invoice_no', 'INV-002')->value('id'), $this->bill())
            ->assertSessionHasErrors('supplier_invoice_no');
        $this->patch($url.'/void', ['reason' => 'Wrong total'])->assertSessionHasNoErrors();
        $this->createInvoice();
        $this->assertDatabaseCount('supplier_invoices', 4);
    }

    public function test_amounts_follow_the_currency_and_dates_cannot_be_in_the_future(): void
    {
        foreach (['10.001', '0', '-5', '1e3', 'abc', ''] as $amount) {
            $this->post(self::URL, $this->bill(['total_amount' => $amount]))->assertSessionHasErrors('total_amount');
        }
        $this->post(self::URL, $this->bill(['currency_code' => 'JPY', 'total_amount' => '10.5']))->assertSessionHasErrors('total_amount');
        $this->post(self::URL, $this->bill(['currency_code' => 'ZZZ']))->assertSessionHasErrors('currency_code');
        $this->post(self::URL, $this->bill(['invoice_date' => now()->addDays(3)->toDateString()]))->assertSessionHasErrors('invoice_date');
        $this->assertDatabaseCount('supplier_invoices', 0);

        $this->createInvoice(['currency_code' => 'JPY', 'total_amount' => '1500']);
        $this->createInvoice(['supplier_invoice_no' => 'INV-002', 'total_amount' => '10.5000']);
        $this->assertSame('10.5000', SupplierInvoice::where('supplier_invoice_no', 'INV-002')->sole()->total_amount);
    }

    public function test_listing_filters_and_searches(): void
    {
        $this->createInvoice();
        $url = $this->createInvoice(['supplier_invoice_no' => 'OTHER-9', 'currency_code' => 'JPY', 'total_amount' => '20', 'invoice_date' => '2026-02-01']);
        $this->patch($url.'/void', ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/supplier-invoices/index')
            ->where('clinicContext.supplierInvoices', true)->has('invoices.data', 2)->where('invoices.data.0.supplier_invoice_no', 'OTHER-9'));
        foreach (['q=other', 'status=void', 'currency=JPY', 'from=2026-02-01'] as $filter) {
            $this->get(self::URL.'?'.$filter)->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)
                ->where('invoices.data.0.supplier_invoice_no', 'OTHER-9'));
        }
        $this->get(self::URL.'?to=2026-01-31&sort=total_amount&dir=asc&q=%25')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 0));
    }

    public function test_each_action_needs_its_own_permission_and_another_clinic_is_closed(): void
    {
        $url = $this->createInvoice();
        $this->revoke(Permission::APPROVE_SUPPLIER_INVOICES);
        $this->revoke(Permission::VOID_SUPPLIER_INVOICES);
        $this->patch($url.'/approve')->assertForbidden();
        $this->patch($url.'/void', ['reason' => 'No'])->assertForbidden();
        $this->revoke(Permission::CREATE_SUPPLIER_INVOICES);
        $this->post(self::URL, $this->bill(['supplier_invoice_no' => 'X']))->assertForbidden();
        $this->revoke(Permission::VIEW_SUPPLIER_INVOICES);
        $this->get(self::URL)->assertForbidden();
        $this->put($url, $this->bill())->assertForbidden();

        $this->grant(Permission::VIEW_SUPPLIER_INVOICES);
        $this->ensureClinic(51);
        $foreign = SupplierInvoice::factory()->create(['clinic_id' => 51, 'created_by' => $this->actor->id,
            'supplier_id' => Supplier::factory()->create(['clinic_id' => 51])->id]);
        $this->get('/clinic/51/supplier-invoices')->assertForbidden();
        $this->put(self::URL.'/'.$foreign->id, $this->bill())->assertNotFound();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1));
        $this->assertDatabaseHas('supplier_invoices', ['id' => $foreign->id, 'status' => 'draft']);
    }

    public function test_database_guards_and_audit_rollback(): void
    {
        $this->createInvoice();
        $draft = (array) DB::table('supplier_invoices')->sole();
        $this->createInvoice(['supplier_invoice_no' => 'INV-002']);
        $url = $this->createInvoice(['supplier_invoice_no' => 'INV-003']);
        $this->patch($url.'/void', ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $before = DB::table('supplier_invoices')->get()->toJson();
        $row = fn (string $number) => DB::table('supplier_invoices')->where('supplier_invoice_no', $number);
        $writes = [
            fn () => $row('INV-001')->delete(),
            fn () => $row('INV-001')->update(['status' => 'approved', 'approved_by' => $this->actor->id]),
            fn () => $row('INV-001')->update(['status' => 'paid']),
            fn () => $row('INV-001')->update(['clinic_id' => 51]),
            fn () => $row('INV-003')->update(['status' => 'draft']),
            fn () => $row('INV-003')->update(['total_amount' => 1]),
            fn () => DB::table('supplier_invoices')->insert([...$draft, 'id' => 90, 'supplier_invoice_no' => 'N', 'status' => 'approved',
                'approved_by' => $this->actor->id]),
            fn () => DB::statement('INSERT OR REPLACE INTO supplier_invoices SELECT * FROM supplier_invoices WHERE supplier_invoice_no = \'INV-001\''),
            fn () => DB::statement('UPDATE OR REPLACE supplier_invoices SET supplier_invoice_no = \'INV-001\' WHERE supplier_invoice_no = \'INV-002\''),
        ];
        foreach ($writes as $number => $write) {
            try {
                $write();
                $this->fail("Forbidden write {$number} was accepted.");
            } catch (QueryException) {
                $this->assertSame($before, DB::table('supplier_invoices')->get()->toJson());
            }
        }
        try {
            SupplierInvoice::where('supplier_invoice_no', 'INV-002')->sole()->delete();
            $this->fail('The model allowed a delete.');
        } catch (LogicException) {
            $this->assertDatabaseHas('supplier_invoices', ['supplier_invoice_no' => 'INV-002', 'status' => 'draft']);
        }

        DB::unprepared("CREATE TEMP TRIGGER fail_invoice_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->post(self::URL, $this->bill(['supplier_invoice_no' => 'INV-004']))->assertServerError();
        $this->assertDatabaseCount('supplier_invoices', 3);
    }

    public function test_local_seeding_is_idempotent(): void
    {
        User::factory()->create(['scope' => 'platform']);
        $this->seed(SupplierInvoiceSeeder::class);
        $count = SupplierInvoice::count();
        $this->assertGreaterThan(0, $count);
        $this->seed(SupplierInvoiceSeeder::class);
        $this->assertSame($count, SupplierInvoice::count());
    }
}
