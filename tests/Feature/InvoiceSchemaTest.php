<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Models\Audit\AuditLog;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceEvent;
use App\Models\Users\User;
use Database\Seeders\Finance\DemoInvoiceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class InvoiceSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private const NOW = '2026-12-20 04:00:00';

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create()->id;
        foreach (['AFN' => 2, 'USD' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    /** @return array{clinic: int, entity: int, branch: int, patient: int} */
    private function clinic(int $clinic): array
    {
        $this->ensureClinic($clinic);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic,
            'registration_status' => 'registered', 'registration_number' => 'R'.$clinic, 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'MAIN', 'name' => 'Test', 'status' => 'draft',
            'is_main_branch' => 1, 'legal_entity_id' => $entity]);
        $patient = DB::table('patients')->insertGetId(['clinic_id' => $clinic, 'patient_no' => 'PT-000001', 'registered_at_branch_id' => $branch,
            'first_name' => 'Demo', 'last_name' => 'Patient', 'birth_date_precision' => 'unknown', 'status' => 'active',
            'created_by' => $this->user, 'created_at' => self::NOW, 'updated_at' => self::NOW]);

        return ['clinic' => $clinic, 'entity' => $entity, 'branch' => $branch, 'patient' => $patient];
    }

    /**
     * @param  array{clinic: int, entity: int, branch: int, patient: int}  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity'], 'patient_id' => $f['patient'],
            'currency_code' => 'AFN', 'status' => 'draft', 'subtotal_snapshot' => 0, 'discount_total_snapshot' => 0, 'tax_total_snapshot' => 0,
            'grand_total_snapshot' => 0, 'created_by' => $this->user, 'created_at' => self::NOW, 'updated_at' => self::NOW];
    }

    /** @return array<string, mixed> */
    private function issue(string $number = 'INV-1'): array
    {
        return ['status' => 'issued', 'invoice_no' => $number, 'issue_date' => '2026-12-20', 'issued_by' => $this->user,
            'issued_at' => self::NOW, 'issue_locale_code' => 'en', 'issue_time_zone' => 'Asia/Kabul'];
    }

    /**
     * @param  array{clinic: int, entity: int, branch: int, patient: int}  $f
     * @param  array<string, mixed>  $override
     */
    private function draft(array $f, array $override = []): int
    {
        return DB::table('invoices')->insertGetId($this->row($f, $override + ['subtotal_snapshot' => 100, 'grand_total_snapshot' => 100]));
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected database constraint rejection.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }

    public function test_replay_indexes_model_factory_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/finance/2026_12_21_120000_create_invoices_table.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('invoices', ['clinic_id', 'invoice_no'], 'unique'));
        $this->assertTrue(Schema::hasIndex('invoices', ['clinic_id', 'id'], 'unique'));
        foreach ([['clinic_id', 'branch_id', 'status'], ['clinic_id', 'legal_entity_id'], ['clinic_id', 'patient_id'], ['currency_code']] as $columns) {
            $this->assertTrue(Schema::hasIndex('invoices', $columns), implode(',', $columns));
        }

        $f = $this->clinic(71);
        $invoice = Invoice::factory()->state(['clinic_id' => 71, 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity'],
            'patient_id' => $f['patient'], 'created_by' => $this->user])->create(['due_date' => '2026-12-31', 'notes' => 'Secret note']);
        $invoice = $invoice->refresh();
        $this->assertSame(InvoiceStatus::Draft, $invoice->status);
        $this->assertSame('0.0000', $invoice->grand_total_snapshot);
        $this->assertSame('2026-12-31', $invoice->due_date?->format('Y-m-d'));
        $this->assertSame('2026-12-31', DB::table('invoices')->value('due_date'));
        $this->assertSame($f['branch'], (int) $invoice->branch->id);
        $this->assertSame($f['patient'], (int) $invoice->patient->id);
        $this->assertSame($f['entity'], (int) $invoice->legalEntity->id);
        $this->assertSame(71, (int) $invoice->clinic->id);
        $this->assertSame($this->user, (int) $invoice->creator->id);
        $this->assertStringNotContainsString('Secret note', $invoice->toJson());

        DB::table('invoice_events')->insert(['clinic_id' => 71, 'invoice_id' => $invoice->id, 'from_status' => null, 'to_status' => 'draft',
            'actor_id' => $this->user, 'occurred_at' => self::NOW]);
        $event = $invoice->events()->firstOrFail();
        $this->assertSame(InvoiceStatus::Draft, $event->to_status);
        foreach ([fn () => $invoice->delete(), fn () => $event->delete(), fn () => $event->forceFill(['actor_id' => $this->user + 999])->save()] as $write) {
            try {
                $write();
                $this->fail('Expected refusal.');
            } catch (LogicException) {
                // expected
            }
        }
        $this->assertSame(1, InvoiceEvent::count());

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_the_enum_matches_the_database_moves(): void
    {
        $f = $this->clinic(71);
        foreach (InvoiceStatus::cases() as $from) {
            foreach (InvoiceStatus::cases() as $to) {
                if ($from === $to) {
                    continue;
                }
                DB::beginTransaction();
                $id = $this->draft($f);
                if ($from !== InvoiceStatus::Draft) {
                    DB::table('invoices')->where('id', $id)->update($from === InvoiceStatus::Void ? ['status' => 'void'] : $this->issue());
                    if (! in_array($from, [InvoiceStatus::Issued, InvoiceStatus::Void], true)) {
                        DB::table('invoices')->where('id', $id)->update(['status' => $from->value]);
                    }
                }
                $change = $from === InvoiceStatus::Draft && $to === InvoiceStatus::Issued ? $this->issue() : ['status' => $to->value];
                try {
                    DB::table('invoices')->where('id', $id)->update($change);
                    $moved = true;
                } catch (QueryException) {
                    $moved = false;
                }
                DB::rollBack();
                // A draft moved anywhere but issued or void would also need the issue fields: refused either way.
                $this->assertSame($from->canMoveTo($to), $moved, "{$from->value} to {$to->value}");
            }
        }
    }

    public function test_parents_are_restrictive_and_tenant_safe(): void
    {
        $a = $this->clinic(71);
        $b = $this->clinic(72);
        $table = DB::table('invoices');
        foreach (['branch_id' => $b['branch'], 'legal_entity_id' => $b['entity'], 'patient_id' => $b['patient'], 'clinic_id' => 9999,
            'currency_code' => 'ZZZ', 'created_by' => 999999] as $column => $value) {
            $this->reject(fn () => $table->insert($this->row($a, [$column => $value])));
        }
        foreach (['clinic_id', 'branch_id', 'legal_entity_id', 'patient_id', 'currency_code', 'status', 'created_by', 'created_at', 'updated_at'] as $column) {
            $this->reject(fn () => $table->insert($this->row($a, [$column => null])));
        }
        $id = $this->draft($a);
        $this->reject(fn () => DB::table('patients')->where('id', $a['patient'])->delete());
        $this->reject(fn () => DB::table('clinic_branches')->where('id', $a['branch'])->delete());
        $this->reject(fn () => DB::table('currencies')->where('code', 'AFN')->delete());
        $this->reject(fn () => DB::table('invoice_events')->insert(['clinic_id' => 72, 'invoice_id' => $id, 'from_status' => null,
            'to_status' => 'draft', 'actor_id' => $this->user, 'occurred_at' => self::NOW]));
        $this->assertSame(1, $table->count());
    }

    public function test_money_bounds_totals_and_currency_decimals(): void
    {
        $f = $this->clinic(71);
        $table = DB::table('invoices');
        foreach ([
            ['subtotal_snapshot' => -1, 'grand_total_snapshot' => -1], ['subtotal_snapshot' => 'x'], ['subtotal_snapshot' => 100000000000, 'grand_total_snapshot' => 100000000000],
            ['subtotal_snapshot' => 100, 'grand_total_snapshot' => 99], ['subtotal_snapshot' => 100, 'discount_total_snapshot' => 101, 'tax_total_snapshot' => 5, 'grand_total_snapshot' => 4],
            ['subtotal_snapshot' => 100.005, 'grand_total_snapshot' => 100.005],
            ['currency_code' => 'JPY', 'subtotal_snapshot' => 100.5, 'grand_total_snapshot' => 100.5],
        ] as $bad) {
            $this->reject(fn () => $table->insert($this->row($f, $bad)));
        }
        $table->insert($this->row($f, ['subtotal_snapshot' => 100.55, 'discount_total_snapshot' => 0.55, 'tax_total_snapshot' => 10.01, 'grand_total_snapshot' => 110.01]));
        $table->insert($this->row($f, ['currency_code' => 'KWD', 'subtotal_snapshot' => 1.125, 'grand_total_snapshot' => 1.125]));
        $table->insert($this->row($f, ['currency_code' => 'JPY', 'subtotal_snapshot' => 500, 'grand_total_snapshot' => 500]));
        $this->reject(fn () => DB::table('invoices')->where('currency_code', 'AFN')->update(['tax_total_snapshot' => 0.001, 'grand_total_snapshot' => 100.001]));
        $this->assertSame(3, $table->count());
    }

    public function test_drafts_issue_and_number_rules(): void
    {
        $f = $this->clinic(71);
        $other = $this->clinic(72);
        $table = DB::table('invoices');
        foreach ([$this->issue(), ['status' => 'void'] + [], ['invoice_no' => 'INV-9'], ['notes' => ' '], ['due_date' => '2026-13-01'], ['due_date' => '2026-12-20 00:00:00']] as $bad) {
            $this->reject(fn () => $table->insert($this->row($f, $bad)));
        }
        $first = $this->draft($f);
        $this->reject(fn () => $table->where('id', $first)->update(['status' => 'issued']));
        foreach (['invoice_no', 'issue_date', 'issued_by', 'issued_at', 'issue_locale_code', 'issue_time_zone'] as $column) {
            $this->reject(fn () => DB::table('invoices')->where('id', $first)->update([$column => null] + $this->issue()));
        }
        $this->reject(fn () => DB::table('invoices')->where('id', $first)->update(['due_date' => '2026-12-19'] + $this->issue()));
        $this->reject(fn () => DB::table('invoices')->where('id', $first)->update(['notes' => 'changed while issuing'] + $this->issue()));
        DB::table('invoices')->where('id', $first)->update($this->issue('INV-1'));

        $second = $this->draft($f);
        $this->reject(fn () => DB::table('invoices')->where('id', $second)->update($this->issue('INV-1')));
        DB::table('invoices')->where('id', $second)->update($this->issue('INV-2'));
        $foreign = $this->draft($other);
        DB::table('invoices')->where('id', $foreign)->update($this->issue('INV-1'));

        $zero = DB::table('invoices')->insertGetId($this->row($f));
        $this->reject(fn () => DB::table('invoices')->where('id', $zero)->update($this->issue('INV-3')));
        $this->assertSame(4, DB::table('invoices')->count());
    }

    public function test_an_issued_invoice_never_changes_and_nothing_is_deleted(): void
    {
        $f = $this->clinic(71);
        $id = $this->draft($f, ['notes' => 'Before issue']);
        $row = fn () => DB::table('invoices')->where('id', $id);
        foreach (['branch_id' => $f['branch'] + 1, 'patient_id' => $f['patient'] + 1, 'currency_code' => 'USD', 'created_at' => '2020-01-01 00:00:00'] as $column => $value) {
            $this->reject(fn () => $row()->update([$column => $value]));
        }
        $row()->update(['notes' => 'Edited draft', 'due_date' => '2026-12-31', 'subtotal_snapshot' => 120, 'grand_total_snapshot' => 120]);
        $row()->update($this->issue());

        foreach ([['notes' => 'x'], ['due_date' => null], ['subtotal_snapshot' => 1, 'grand_total_snapshot' => 1], ['invoice_no' => 'INV-X'], ['issue_date' => '2026-12-21'], ['issue_time_zone' => 'UTC']] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $row()->update(['status' => 'partly_paid', 'updated_at' => '2026-12-21 00:00:00']);
        $row()->update(['status' => 'paid']);
        $this->reject(fn () => $row()->update(['status' => 'void']));
        $row()->update(['status' => 'issued']);
        $row()->update(['status' => 'void']);
        foreach ([['status' => 'issued'], ['updated_at' => '2026-12-22 00:00:00']] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $this->reject(fn () => $row()->delete());

        $draft = $this->draft($f);
        $this->reject(fn () => DB::table('invoices')->where('id', $draft)->update(['status' => 'void', 'notes' => 'x']));
        DB::table('invoices')->where('id', $draft)->update(['status' => 'void']);
        $this->reject(fn () => DB::table('invoices')->where('id', $draft)->delete());
        $this->assertSame(2, DB::table('invoices')->count());
    }

    public function test_events_follow_one_another_need_a_void_reason_and_are_retained(): void
    {
        $f = $this->clinic(71);
        $id = $this->draft($f);
        $event = fn (?string $from, string $to, ?string $reason = null) => DB::table('invoice_events')->insert(['clinic_id' => 71, 'invoice_id' => $id,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $this->user, 'occurred_at' => self::NOW, 'reason' => $reason]);

        $this->reject(fn () => $event(null, 'issued'));
        $this->reject(fn () => $event('draft', 'void', 'x'));
        $event(null, 'draft');
        $this->reject(fn () => $event(null, 'draft'));
        $this->reject(fn () => $event('draft', 'issued'));
        DB::table('invoices')->where('id', $id)->update(['status' => 'void']);
        $this->reject(fn () => $event('draft', 'void'));
        $this->reject(fn () => $event('draft', 'void', '  '));
        $this->reject(fn () => $event('issued', 'void', 'wrong chain'));
        $event('draft', 'void', 'Entered twice');
        $this->reject(fn () => DB::table('invoice_events')->update(['reason' => 'other']));
        $this->reject(fn () => DB::table('invoice_events')->delete());
        $this->assertSame(2, DB::table('invoice_events')->count());
    }

    public function test_the_demo_seeder_makes_one_audited_draft_per_demo_clinic_and_rolls_back_on_audit_failure(): void
    {
        $this->clinic(71);
        DB::table('clinics')->where('id', 71)->update(['code' => 'DEMO-KABUL']);
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $this->user, 'role_id' => $role, 'assigned_at' => now()]);

        DB::unprepared("CREATE TRIGGER fail_invoice_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'invoice.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seed(DemoInvoiceSeeder::class);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('invoices')->count());
            $this->assertSame(0, DB::table('invoice_events')->count());
        }
        DB::unprepared('DROP TRIGGER fail_invoice_audit');

        $this->seed(DemoInvoiceSeeder::class);
        $this->seed(DemoInvoiceSeeder::class);
        $invoice = Invoice::sole();
        $this->assertSame(InvoiceStatus::Draft, $invoice->status);
        $this->assertNull($invoice->invoice_no);
        $this->assertSame('0.0000', $invoice->grand_total_snapshot);
        $this->assertSame(1, DB::table('invoice_events')->count());
        $this->assertSame(1, AuditLog::where('action', 'invoice.created')->count());
        $this->assertStringContainsString('DemoInvoiceSeeder::class,', (string) file_get_contents(base_path('database/seeders/DemoDataSeeder.php')));
    }
}
