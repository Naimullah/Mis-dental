<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\AccountingPeriod;
use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\AccountingPeriodSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class AccountingPeriodTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/accounting-periods';

    private int $entity;

    private int $otherEntity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $actor = $this->clinicUiAdmin();
        $this->entity = (int) DB::table('clinic_legal_entities')->where('clinic_id', 50)->value('id');
        $this->grant(Permission::VIEW_ACCOUNTING_PERIODS, Permission::CREATE_ACCOUNTING_PERIODS, Permission::UPDATE_ACCOUNTING_PERIODS);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->otherEntity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 51, 'country_code' => 'AF', 'legal_name' => 'Other clinic Ltd', 'registration_number' => 'OTHER-51',
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    public function test_close_shows_and_records_drafts_only_within_the_period(): void
    {
        $id = $this->create();
        foreach (['2025-12-31','2026-01-01','2026-12-31','2027-01-01'] as $date) {
            \App\Models\Finance\JournalEntry::factory()->create(['clinic_id' => 50, 'legal_entity_id' => $this->entity,
                'created_by' => auth()->id(), 'accounting_date' => $date]);
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('periods.data.0.draft_journals', 2));
        $this->post(self::URL."/$id/start-closing")->assertSessionHasNoErrors();
        $this->post(self::URL."/$id/close")->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'draft_journals', 'new_value' => '2']);
        $this->assertDatabaseCount('journal_entries', 4);
    }

    private function create(array $overrides = []): int
    {
        $period = new AccountingPeriod;
        $period->forceFill($overrides + [
            'clinic_id' => 50, 'legal_entity_id' => $this->entity, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => 'open',
        ]);
        $period->save();

        return $period->id;
    }

    public function test_create_update_and_named_state_changes_are_transactionally_audited(): void
    {
        $this->post(self::URL, ['legal_entity_id' => $this->entity, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])->assertSessionHasNoErrors();
        $period = AccountingPeriod::query()->where('clinic_id', 50)->sole();
        $this->get(self::URL.'?q=Test%20Clinic')->assertInertia(fn (Assert $page) => $page->where('periods.total', 1));
        $this->put(self::URL.'/'.$period->id, ['legal_entity_id' => $this->entity, 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-31'])->assertSessionHasNoErrors();
        $this->post(self::URL.'/'.$period->id.'/start-closing')->assertSessionHasNoErrors();
        $this->post(self::URL.'/'.$period->id.'/close')->assertSessionHasNoErrors();
        $period->refresh();
        $this->assertSame('closed', $period->status->value);
        $this->assertSame((int) auth()->id(), (int) $period->closed_by);
        $this->assertNotNull($period->closed_at);
        $this->put(self::URL.'/'.$period->id, ['legal_entity_id' => $this->entity, 'starts_on' => '2026-01-01', 'ends_on' => '2027-02-01'])->assertSessionHasErrors('period');
        $this->post(self::URL.'/'.$period->id.'/reopen')->assertSessionHasNoErrors();
        $period->refresh();
        $this->assertSame('open', $period->status->value);
        $this->assertNull($period->closed_by);
        $logs = AuditLog::query()->where('entity_type', 'accounting_period')->get();
        $this->assertEqualsCanonicalizing([
            'clinic.accounting_period_created', 'clinic.accounting_period_updated', 'clinic.accounting_period_closing_started',
            'clinic.accounting_period_closed', 'clinic.accounting_period_reopened',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(50, (int) $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_another_clinic_entity_and_row_cannot_be_linked_read_or_changed(): void
    {
        $other = new AccountingPeriod;
        $other->forceFill(['clinic_id' => 51, 'legal_entity_id' => $this->otherEntity, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => 'open']);
        $other->save();
        $this->post(self::URL, ['legal_entity_id' => $this->otherEntity, 'starts_on' => '2026-01-01'])->assertSessionHasErrors('legal_entity_id');
        $this->put(self::URL.'/'.$other->id, ['legal_entity_id' => $this->entity, 'starts_on' => '2026-01-01'])->assertNotFound();
        $this->get('/clinic/51/accounting-periods')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('periods'));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/accounting-periods/index')->where('periods.total', 0));
        $this->assertDatabaseHas('accounting_periods', ['id' => $other->id, 'clinic_id' => 51, 'legal_entity_id' => $this->otherEntity]);
    }

    public function test_invalid_state_transition_and_overlapping_dates_are_rejected(): void
    {
        $id = $this->create();
        $this->post(self::URL.'/'.$id.'/close')->assertSessionHasErrors('period');
        $this->post(self::URL, ['legal_entity_id' => $this->entity, 'starts_on' => '2026-06-01', 'ends_on' => '2027-01-01'])->assertSessionHasErrors('starts_on');
        $this->assertDatabaseHas('accounting_periods', ['id' => $id, 'status' => 'open']);
    }

    public function test_archive_restore_and_database_constraints_are_scoped_and_checked(): void
    {
        $id = $this->create(['ends_on' => null]);
        $this->delete(self::URL.'/'.$id)->assertSessionHasNoErrors();
        $this->post(self::URL.'/'.$id.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounting_periods', ['id' => $id, 'deleted_at' => null]);
        $columns = array_column(DB::select('PRAGMA table_info(accounting_periods)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'legal_entity_id', 'starts_on', 'ends_on', 'status', 'closed_by', 'closed_at', 'deleted_at'], $columns);
        foreach ([
            fn () => DB::table('accounting_periods')->insert(['clinic_id' => 50, 'legal_entity_id' => $this->otherEntity, 'starts_on' => '2028-01-01', 'status' => 'open']),
            fn () => DB::table('accounting_periods')->insert(['clinic_id' => 50, 'legal_entity_id' => $this->entity, 'starts_on' => '2028-01-01', 'status' => 'invalid']),
            fn () => DB::table('accounting_periods')->insert(['clinic_id' => 50, 'legal_entity_id' => $this->entity, 'starts_on' => '2028-01-01', 'ends_on' => '2027-01-01', 'status' => 'open']),
        ] as $write) {
            try {
                $write();
                $this->fail('The database accepted an invalid accounting period.');
            } catch (QueryException) {
                $this->assertDatabaseCount('accounting_periods', 1);
            }
        }
    }

    public function test_demo_seeder_is_idempotent_and_audits_each_period(): void
    {
        $this->seed(AccountingPeriodSeeder::class);
        $this->seed(AccountingPeriodSeeder::class);
        $this->assertSame(2, DB::table('accounting_periods')->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'clinic.accounting_period_created')->where('source', 'console')->count());
    }
}
