<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\PayrollPeriod;
use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\PayrollPeriodSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BypassesBranchLifecycle;
use Tests\TestCase;

final class PayrollPeriodTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;
    use BypassesBranchLifecycle;

    private const URL = '/clinic/50/payroll-periods';

    private int $entity;

    private int $otherEntity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $actor = $this->clinicUiAdmin();
        $this->entity = (int) DB::table('clinic_legal_entities')->where('clinic_id', 50)->value('id');
        $this->grant(Permission::VIEW_PAYROLL_PERIODS, Permission::CREATE_PAYROLL_PERIODS, Permission::UPDATE_PAYROLL_PERIODS);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->otherEntity = $this->entity(51, 'OTHER-51');
        $this->actingAs($actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function entity(int $clinic, string $number, string $status = 'registered'): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => $number.' Ltd', 'registration_number' => $number,
            'registration_status' => $status, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function input(array $overrides = []): array
    {
        return $overrides + ['legal_entity_id' => $this->entity, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'payment_due_on' => '2026-02-05'];
    }

    private function row(array $overrides = []): int
    {
        return DB::table('payroll_periods')->insertGetId($overrides + ['clinic_id' => 50, 'status' => 'open'] + $this->input());
    }

    public function test_create_update_and_every_named_move_are_audited(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $id = PayrollPeriod::query()->where('clinic_id', 50)->sole()->id;
        $this->put(self::URL.'/'.$id, $this->input(['end_date' => '2026-02-10', 'payment_due_on' => '2026-02-20']))->assertSessionHasNoErrors();
        foreach (['start-processing', 'return-to-open', 'start-processing', 'close'] as $move) {
            $this->post(self::URL.'/'.$id.'/'.$move)->assertSessionHasNoErrors();
        }

        $this->assertDatabaseHas('payroll_periods', ['id' => $id, 'status' => 'closed', 'start_date' => '2026-01-01', 'end_date' => '2026-02-10', 'payment_due_on' => '2026-02-20']);
        $logs = AuditLog::query()->where('entity_type', 'payroll_period')->get();
        $this->assertEqualsCanonicalizing([
            'clinic.payroll_period_created', 'clinic.payroll_period_updated', 'clinic.payroll_period_processing_started',
            'clinic.payroll_period_returned_to_open', 'clinic.payroll_period_processing_started', 'clinic.payroll_period_closed',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(50, (int) $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'end_date', 'old_value' => '2026-01-31', 'new_value' => '2026-02-10']);
    }

    public function test_invalid_moves_and_changes_outside_open_are_rejected_and_audited(): void
    {
        $id = $this->row();
        $url = self::URL.'/'.$id;
        foreach (['close', 'return-to-open'] as $move) {
            $this->post($url.'/'.$move)->assertSessionHasErrors('period');
        }
        $this->post($url.'/restore')->assertSessionHasErrors('period');
        $this->post($url.'/start-processing')->assertSessionHasNoErrors();
        $this->put($url, $this->input(['end_date' => '2026-02-01']))->assertSessionHasErrors('period');
        $this->delete($url)->assertSessionHasErrors('period');
        $this->post($url.'/close')->assertSessionHasNoErrors();
        foreach (['start-processing', 'return-to-open', 'close'] as $move) {
            $this->post($url.'/'.$move)->assertSessionHasErrors('period');
        }
        $this->put($url, $this->input())->assertSessionHasErrors('period');
        $this->delete($url)->assertSessionHasErrors('period');

        $this->assertDatabaseHas('payroll_periods', ['id' => $id, 'status' => 'closed', 'end_date' => '2026-01-31', 'deleted_at' => null]);
        // Refusals stay in the audit log although nothing else was written.
        $this->assertSame(10, AuditLog::query()->where('entity_type', 'payroll_period')->where('result', 'failure')->count());
    }

    public function test_overlap_includes_the_shared_boundary_day_per_legal_entity(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['start_date' => '2026-01-31', 'end_date' => '2026-02-28']))->assertSessionHasErrors('start_date');
        $this->post(self::URL, $this->input(['start_date' => '2025-12-01', 'end_date' => '2026-01-01']))->assertSessionHasErrors('start_date');
        $this->post(self::URL, $this->input(['start_date' => '2026-02-01', 'end_date' => '2026-02-28']))->assertSessionHasNoErrors();
        $second = $this->entity(50, 'SECOND-50');
        $this->post(self::URL, $this->input(['legal_entity_id' => $second]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payroll_periods', 3);
    }

    public function test_input_is_validated_and_only_registered_entities_are_accepted(): void
    {
        $this->post(self::URL, [])->assertSessionHasErrors(['legal_entity_id', 'start_date', 'end_date', 'payment_due_on']);
        $this->post(self::URL, $this->input(['end_date' => '2025-12-31', 'payment_due_on' => '2025-12-31']))->assertSessionHasErrors(['end_date', 'payment_due_on']);
        $this->post(self::URL, $this->input(['clinic_id' => 51, 'status' => 'closed']))->assertSessionHasErrors(['clinic_id', 'status']);
        $draft = $this->entity(50, 'DRAFT-50', 'draft');
        $this->post(self::URL, $this->input(['legal_entity_id' => $draft]))->assertSessionHasErrors('legal_entity_id');
        $this->assertDatabaseCount('payroll_periods', 0);
        // The pay date is configured per period: it may fall before the period ends.
        $this->post(self::URL, $this->input(['payment_due_on' => '2026-01-20']))->assertSessionHasNoErrors();
    }

    public function test_another_clinic_record_cannot_be_linked_read_or_changed(): void
    {
        $other = $this->row(['clinic_id' => 51, 'legal_entity_id' => $this->otherEntity]);
        $this->post(self::URL, $this->input(['legal_entity_id' => $this->otherEntity]))->assertSessionHasErrors('legal_entity_id');
        $this->put(self::URL.'/'.$other, $this->input())->assertNotFound();
        $this->post(self::URL.'/'.$other.'/start-processing')->assertNotFound();
        $this->delete(self::URL.'/'.$other)->assertNotFound();
        $this->post(self::URL.'/'.$other.'/restore')->assertNotFound();
        $this->get('/clinic/51/payroll-periods')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('periods'));
        $this->post('/clinic/51/payroll-periods', $this->input(['legal_entity_id' => $this->otherEntity]))->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/payroll-periods/index')->where('periods.total', 0)->has('legalEntities', 1));
        $this->assertDatabaseHas('payroll_periods', ['id' => $other, 'status' => 'open', 'deleted_at' => null]);
    }

    public function test_permissions_default_to_deny(): void
    {
        $id = $this->row();
        $permissions = DB::table('permissions')->whereIn('code', [Permission::CREATE_PAYROLL_PERIODS, Permission::UPDATE_PAYROLL_PERIODS])->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $permissions)->delete();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('abilities', ['view' => true, 'create' => false, 'update' => false]));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL.'/'.$id, $this->input())->assertForbidden();
        $this->post(self::URL.'/'.$id.'/start-processing')->assertForbidden();
        $this->delete(self::URL.'/'.$id)->assertForbidden();
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->where('code', Permission::VIEW_PAYROLL_PERIODS)->pluck('id'))->delete();
        $this->get(self::URL)->assertForbidden();
    }

    public function test_list_search_filter_sort_and_pagination(): void
    {
        foreach (range(1, 26) as $month) {
            $start = now()->setDate(2024, 1, 1)->addMonthsNoOverflow($month - 1);
            $this->row(['start_date' => $start->toDateString(), 'end_date' => $start->copy()->endOfMonth()->toDateString(), 'payment_due_on' => $start->copy()->addMonth()->toDateString()]);
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('periods.total', 26)->has('periods.data', 25)->where('periods.data.0.start_date', '2026-02-01'));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('periods.data', 1)->where('periods.data.0.start_date', '2024-01-01'));
        $this->get(self::URL.'?sort=payment_due_on&dir=asc')->assertInertia(fn (Assert $page) => $page->where('periods.data.0.start_date', '2024-01-01'));
        $this->get(self::URL.'?q=nothing')->assertInertia(fn (Assert $page) => $page->where('periods.total', 0));
        $this->get(self::URL.'?q=Test%20Clinic')->assertInertia(fn (Assert $page) => $page->where('periods.total', 26));
        $this->get(self::URL.'?status=closed')->assertInertia(fn (Assert $page) => $page->where('periods.total', 0));
    }

    public function test_archive_and_restore_recheck_entity_and_overlap(): void
    {
        $this->withoutBranchLifecycleGuard();
        $id = $this->row();
        $this->delete(self::URL.'/'.$id)->assertSessionHasNoErrors();
        $this->get(self::URL.'?status=archived')->assertInertia(fn (Assert $page) => $page->where('periods.total', 1));
        $this->post(self::URL.'/'.$id.'/restore')->assertSessionHasNoErrors();
        $this->delete(self::URL.'/'.$id)->assertSessionHasNoErrors();
        $replacement = $this->row();
        $this->post(self::URL.'/'.$id.'/restore')->assertSessionHasErrors('start_date');
        DB::table('payroll_periods')->where('id', $replacement)->update(['deleted_at' => now()]);
        DB::table('clinic_branches')->where('clinic_id', 50)->update(['status' => 'draft']);
        DB::table('clinic_legal_entities')->where('id', $this->entity)->update(['registration_status' => 'retired']);
        DB::table('clinics')->where('id', 50)->update(['status' => 'active']);
        $this->post(self::URL.'/'.$id.'/restore')->assertSessionHasErrors('legal_entity_id');
        $this->assertNotNull(DB::table('payroll_periods')->where('id', $id)->value('deleted_at'));
    }

    public function test_database_guards_reject_invalid_rows_and_moves(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(payroll_periods)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'legal_entity_id', 'start_date', 'end_date', 'payment_due_on', 'status', 'deleted_at'], $columns);
        $id = $this->row();
        $next = ['start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'payment_due_on' => '2027-02-05'];
        $table = fn () => DB::table('payroll_periods')->where('id', $id);
        $reject = function (callable $write): void {
            try {
                $write();
                $this->fail('The database accepted an invalid payroll period write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('payroll_periods', 1);
            }
        };

        $reject(fn () => $this->row(['legal_entity_id' => $this->otherEntity] + $next));
        $reject(fn () => $this->row(['status' => 'processing'] + $next));
        $reject(fn () => $this->row(['end_date' => '2026-12-31'] + $next));
        $reject(fn () => $this->row(['payment_due_on' => '2026-12-31'] + $next));
        $reject(fn () => $this->row(['start_date' => '2027-01-01 00:00:00'] + $next));
        $reject(fn () => $this->row(['start_date' => '2026-01-31'] + $next));
        $reject(fn () => DB::insert("INSERT OR REPLACE INTO payroll_periods (id, clinic_id, legal_entity_id, start_date, end_date, payment_due_on, status) VALUES (?, 50, ?, '2027-01-01', '2027-01-31', '2027-02-05', 'open')", [$id, $this->entity]));
        $reject(fn () => $table()->delete());
        $reject(fn () => $table()->update(['clinic_id' => 51, 'legal_entity_id' => $this->otherEntity]));
        $reject(fn () => $table()->update(['status' => 'closed']));
        $table()->update(['status' => 'processing']);
        $reject(fn () => $table()->update(['end_date' => '2026-02-01']));
        $reject(fn () => $table()->update(['deleted_at' => now()]));
        $table()->update(['status' => 'closed']);
        $reject(fn () => $table()->update(['status' => 'open']));
        $reject(fn () => $table()->update(['payment_due_on' => '2026-03-01']));
    }

    public function test_demo_seeder_is_idempotent_and_audits_each_period(): void
    {
        $this->seed(PayrollPeriodSeeder::class);
        $this->seed(PayrollPeriodSeeder::class);
        $this->assertSame(2, DB::table('payroll_periods')->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'clinic.payroll_period_created')->where('source', 'console')->count());
    }
}
