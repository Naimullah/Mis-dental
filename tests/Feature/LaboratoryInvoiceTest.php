<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\DentalLaboratorySeeder;
use Database\Seeders\Laboratory\LaboratoryInvoiceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** Table 151: bills from a clinic's dental laboratories. */
final class LaboratoryInvoiceTest extends TestCase
{
    use BuildsBilledCases, BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private const URL = '/clinic/50/laboratory-invoices';

    private User $actor;

    private int $laboratory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->grant(Permission::VIEW_LABORATORY_INVOICES, Permission::CREATE_LABORATORY_INVOICES, Permission::UPDATE_LABORATORY_INVOICES,
            Permission::APPROVE_LABORATORY_INVOICES, Permission::VOID_LABORATORY_INVOICES);
        foreach (['AFN' => 2, 'JPY' => 0] as $code => $units) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $units, 'is_active' => true]);
        }
        $this->laboratory = DentalLaboratory::factory()->create(['clinic_id' => 50])->id;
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
        return ['laboratory_id' => $this->laboratory, 'invoice_no' => 'INV-001', 'issued_on' => '2026-01-15',
            'currency_code' => 'AFN', 'total_amount' => '1500.25', ...$over];
    }

    /** @param array<string, mixed> $over */
    private function createInvoice(array $over = []): string
    {
        $this->post(self::URL, $this->bill($over))->assertRedirect()->assertSessionHasNoErrors();

        return self::URL.'/'.LaboratoryInvoice::where('clinic_id', 50)->max('id');
    }

    public function test_create_edit_approve_and_void_are_named_audited_steps(): void
    {
        $url = $this->createInvoice(['invoice_no' => '  TYPED-77 ']);
        $this->assertDatabaseHas('laboratory_invoices', ['clinic_id' => 50, 'invoice_no' => 'TYPED-77', 'status' => 'draft',
            'created_by' => $this->actor->id, 'approved_by' => null]);
        $this->put($url, $this->bill(['invoice_no' => 'TYPED-77', 'total_amount' => '1600']))->assertSessionHasNoErrors();
        $this->put($url, $this->bill(['invoice_no' => 'TYPED-77', 'total_amount' => '1600']))->assertSessionHasNoErrors();
        $this->coverTotal((int) basename($url));
        $this->patch($url.'/approve')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('laboratory_invoices', ['status' => 'approved', 'approved_by' => $this->actor->id]);

        $this->put($url, $this->bill(['total_amount' => '1']))->assertSessionHasErrors('invoice');
        $this->patch($url.'/approve')->assertSessionHasErrors('invoice');
        $this->patch($url.'/void')->assertSessionHasErrors('reason');
        $this->patch($url.'/void', ['reason' => 'Entered twice'])->assertSessionHasNoErrors();
        $this->patch($url.'/void', ['reason' => 'Again'])->assertSessionHasErrors('invoice');
        $this->patch($url.'/approve')->assertSessionHasErrors('invoice');
        $this->delete($url)->assertMethodNotAllowed();
        $this->assertDatabaseHas('laboratory_invoices', ['status' => 'void', 'approved_by' => $this->actor->id]);

        $logs = AuditLog::where('entity_type', 'laboratory_invoice')->get();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.laboratory_invoice_'.$event,
            ['created', 'updated', 'approved', 'voided']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $changes = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        $this->assertContains('Entered twice', $changes->where('field', 'reason')->pluck('new_value')->all());
        $this->assertSame(['changed'], $changes->where('field', 'invoice_no')->pluck('new_value')->unique()->values()->all());
    }

    public function test_linking_another_clinics_or_an_archived_laboratory_is_rejected(): void
    {
        $this->ensureClinic(51);
        $other = DentalLaboratory::factory()->create(['clinic_id' => 51])->id;
        $archived = DentalLaboratory::factory()->create(['clinic_id' => 50]);
        DB::table('dental_laboratories')->where('id', $archived->id)->update(['status' => 'inactive']);
        $archived->delete();
        foreach ([$other, $archived->id, 9999] as $id) {
            $this->post(self::URL, $this->bill(['laboratory_id' => $id]))->assertSessionHasErrors('laboratory_id');
        }
        foreach (['clinic_id' => 51, 'status' => 'approved', 'approved_by' => 1] as $field => $value) {
            $this->post(self::URL, $this->bill([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->assertDatabaseCount('laboratory_invoices', 0);
    }

    public function test_the_number_is_unique_per_laboratory_until_the_invoice_is_void(): void
    {
        $url = $this->createInvoice();
        $this->post(self::URL, $this->bill())->assertSessionHasErrors('invoice_no');
        $second = DentalLaboratory::factory()->create(['clinic_id' => 50])->id;
        $this->createInvoice(['laboratory_id' => $second]);
        $this->createInvoice(['invoice_no' => 'INV-002']);
        $this->put(self::URL.'/'.LaboratoryInvoice::where('invoice_no', 'INV-002')->value('id'), $this->bill())->assertSessionHasErrors('invoice_no');
        $this->patch($url.'/void', ['reason' => 'Wrong total'])->assertSessionHasNoErrors();
        $this->createInvoice();
        $this->assertDatabaseCount('laboratory_invoices', 4);
    }

    public function test_amounts_follow_the_currency_and_dates_cannot_be_in_the_future(): void
    {
        foreach (['10.001', '0', '-5', '1e3', 'abc', ''] as $amount) {
            $this->post(self::URL, $this->bill(['total_amount' => $amount]))->assertSessionHasErrors('total_amount');
        }
        $this->post(self::URL, $this->bill(['currency_code' => 'JPY', 'total_amount' => '10.5']))->assertSessionHasErrors('total_amount');
        $this->post(self::URL, $this->bill(['currency_code' => 'ZZZ']))->assertSessionHasErrors('currency_code');
        $this->post(self::URL, $this->bill(['issued_on' => now()->addDays(3)->toDateString()]))->assertSessionHasErrors('issued_on');
        $this->assertDatabaseCount('laboratory_invoices', 0);

        $this->createInvoice(['currency_code' => 'JPY', 'total_amount' => '1500']);
        $url = $this->createInvoice(['invoice_no' => 'INV-002', 'total_amount' => '10.5000']);
        $this->assertSame('10.5000', LaboratoryInvoice::where('invoice_no', 'INV-002')->sole()->total_amount);
        DB::table('currencies')->where('code', 'AFN')->update(['minor_units' => 0]);
        $this->patch($url.'/approve')->assertSessionHasErrors('total_amount');
        $this->assertDatabaseHas('laboratory_invoices', ['invoice_no' => 'INV-002', 'status' => 'draft']);
    }

    public function test_listing_filters_and_searches(): void
    {
        $this->createInvoice();
        $url = $this->createInvoice(['invoice_no' => 'OTHER-9', 'currency_code' => 'JPY', 'total_amount' => '20', 'issued_on' => '2026-02-01']);
        $this->coverTotal((int) basename($url));
        $this->patch($url.'/approve')->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/laboratory-invoices/index')
            ->where('clinicContext.laboratoryInvoices', true)->has('invoices.data', 2)->where('invoices.data.0.invoice_no', 'OTHER-9'));
        foreach (['q=other', 'status=approved', 'currency=JPY', 'from=2026-02-01'] as $filter) {
            $this->get(self::URL.'?'.$filter)->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.invoice_no', 'OTHER-9'));
        }
        $this->get(self::URL.'?to=2026-01-31&sort=total_amount&dir=asc&q=%25')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 0));
    }

    public function test_each_action_needs_its_own_permission_and_another_clinic_is_closed(): void
    {
        $url = $this->createInvoice();
        $this->revoke(Permission::APPROVE_LABORATORY_INVOICES);
        $this->revoke(Permission::VOID_LABORATORY_INVOICES);
        $this->patch($url.'/approve')->assertForbidden();
        $this->patch($url.'/void', ['reason' => 'No'])->assertForbidden();
        $this->revoke(Permission::CREATE_LABORATORY_INVOICES);
        $this->post(self::URL, $this->bill(['invoice_no' => 'X']))->assertForbidden();
        $this->revoke(Permission::VIEW_LABORATORY_INVOICES);
        $this->get(self::URL)->assertForbidden();
        $this->put($url, $this->bill())->assertForbidden();

        $this->grant(Permission::VIEW_LABORATORY_INVOICES);
        $this->ensureClinic(51);
        $foreign = LaboratoryInvoice::factory()->create(['clinic_id' => 51, 'created_by' => $this->actor->id,
            'laboratory_id' => DentalLaboratory::factory()->create(['clinic_id' => 51])->id]);
        $this->get('/clinic/51/laboratory-invoices')->assertForbidden();
        $this->put(self::URL.'/'.$foreign->id, $this->bill())->assertNotFound();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1));
        $this->assertDatabaseHas('laboratory_invoices', ['id' => $foreign->id, 'status' => 'draft']);
    }

    public function test_database_guards_and_audit_rollback(): void
    {
        $url = $this->createInvoice();
        $draft = (array) DB::table('laboratory_invoices')->sole();
        $this->coverTotal((int) basename($url));
        $this->patch($url.'/approve')->assertSessionHasNoErrors();
        $this->createInvoice(['invoice_no' => 'INV-002']);
        $before = DB::table('laboratory_invoices')->get()->toJson();
        $first = fn () => DB::table('laboratory_invoices')->where('invoice_no', 'INV-001');
        $second = fn () => DB::table('laboratory_invoices')->where('invoice_no', 'INV-002');
        $writes = [
            fn () => $first()->delete(),
            fn () => $first()->update(['total_amount' => 1]),
            fn () => $first()->update(['status' => 'draft', 'approved_by' => null]),
            fn () => $first()->update(['status' => 'paid']),
            fn () => $second()->update(['status' => 'partly_paid', 'approved_by' => $this->actor->id]),
            fn () => $second()->update(['status' => 'approved']),
            fn () => $second()->update(['clinic_id' => 51]),
            fn () => DB::table('laboratory_invoices')->insert([...$draft, 'id' => 90, 'invoice_no' => 'N', 'status' => 'approved', 'approved_by' => $this->actor->id]),
            fn () => DB::statement('INSERT OR REPLACE INTO laboratory_invoices SELECT * FROM laboratory_invoices WHERE invoice_no = \'INV-001\''),
            fn () => DB::statement('UPDATE OR REPLACE laboratory_invoices SET invoice_no = \'INV-001\' WHERE invoice_no = \'INV-002\''),
        ];
        foreach ($writes as $number => $write) {
            try {
                $write();
                $this->fail("Forbidden write {$number} was accepted.");
            } catch (QueryException) {
                $this->assertSame($before, DB::table('laboratory_invoices')->get()->toJson());
            }
        }
        try {
            LaboratoryInvoice::where('invoice_no', 'INV-002')->sole()->delete();
            $this->fail('The model allowed a delete.');
        } catch (LogicException) {
            $this->assertDatabaseHas('laboratory_invoices', ['invoice_no' => 'INV-002', 'status' => 'draft']);
        }

        DB::unprepared("CREATE TRIGGER fail_invoice_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->post(self::URL, $this->bill(['invoice_no' => 'INV-003']))->assertServerError();
        $this->assertDatabaseCount('laboratory_invoices', 2);
    }

    public function test_local_seeding_is_idempotent(): void
    {
        $this->seed(DentalLaboratorySeeder::class);
        User::factory()->create(['scope' => 'platform']);
        $this->seed(LaboratoryInvoiceSeeder::class);
        $count = LaboratoryInvoice::count();
        $this->assertGreaterThan(0, $count);
        $this->seed(LaboratoryInvoiceSeeder::class);
        $this->assertSame($count, LaboratoryInvoice::count());
    }
}
