<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceItem;
use App\Models\TreatmentPlans\TreatmentSession;
use Database\Seeders\Finance\DemoInvoiceItemSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class InvoiceItemSchemaTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const NOW = '2026-12-19 04:00:00';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['AFN' => 2, 'USD' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    /** @return array<string, int> */
    private function office(int $clinic): array
    {
        $f = $this->fixture($clinic, true);
        $f['entity'] = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic, 'registration_status' => 'registered',
            'registration_number' => 'R-'.$clinic, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['legal_entity_id' => $f['entity']]);

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function invoice(array $f, array $override = []): int
    {
        return DB::table('invoices')->insertGetId($override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity'],
            'patient_id' => $f['patient'], 'currency_code' => 'AFN', 'status' => 'draft', 'created_by' => $f['user'], 'created_at' => self::NOW, 'updated_at' => self::NOW]);
    }

    /**
     * A procedure of an in-progress session of the patient, moved to the wanted status.
     *
     * @param  array<string, int>  $f
     */
    private function procedure(array $f, string $status = 'performed', ?int $patient = null, string $fee = '1500.50', string $currency = 'AFN'): int
    {
        $session = TreatmentSession::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient ?? $f['patient'],
            'dentist_id' => $f['dentist'], 'plan_id' => null, 'created_by' => $f['user']])->moved(['in_progress'], $f['user'])->create();
        $id = DB::table('session_procedures')->insertGetId(['clinic_id' => $f['clinic'], 'session_id' => $session->id,
            'clinic_service_id' => ClinicService::factory()->create(['clinic_id' => $f['clinic']])->id, 'actual_fee' => $fee, 'currency_code' => $currency,
            'performed_at' => self::NOW, 'status' => 'planned', 'created_by' => $f['user'], 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        if ($status !== 'planned') {
            DB::table('session_procedures')->where('id', $id)->update(['status' => 'performed']);
        }
        if ($status === 'signed') {
            DB::table('session_procedures')->where('id', $id)->update(['status' => 'signed', 'signed_at' => self::NOW, 'signed_by' => $f['user']]);
        }

        return $id;
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, int $invoice, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'invoice_id' => $invoice, 'procedure_id' => null, 'description_snapshot' => 'Consultation',
            'quantity' => 1, 'unit_price_snapshot' => 100, 'line_discount_snapshot' => 0, 'tax_code_id' => null, 'tax_amount_snapshot' => 0,
            'line_total_snapshot' => 100, 'created_by' => $f['user'], 'created_at' => self::NOW, 'updated_at' => self::NOW];
    }

    /**
     * @param  array<string, int>  $f
     * @return array<string, mixed>
     */
    private function billed(array $f, int $invoice, int $procedure, string $fee = '1500.50'): array
    {
        return $this->row($f, $invoice, ['procedure_id' => $procedure, 'unit_price_snapshot' => $fee, 'line_total_snapshot' => $fee]);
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

    private function table(): Builder
    {
        return DB::table('invoice_items');
    }

    public function test_replay_indexes_model_factory_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/finance/2026_12_21_130000_create_invoice_items_table.php');
        $migration->down();
        $migration->up();
        foreach ([['clinic_id', 'invoice_id', 'id'], ['clinic_id', 'procedure_id'], ['tax_code_id']] as $columns) {
            $this->assertTrue(Schema::hasIndex('invoice_items', $columns), implode(',', $columns));
        }
        $this->assertTrue(Schema::hasIndex('invoice_items', ['clinic_id', 'id'], 'unique'));

        $f = $this->office(61);
        $invoice = $this->invoice($f);
        $line = InvoiceItem::factory()->state(['clinic_id' => 61, 'invoice_id' => $invoice, 'created_by' => $f['user']])->create()->refresh();
        $this->assertSame('100.0000', $line->line_total_snapshot);
        $this->assertSame($invoice, (int) $line->invoice->id);
        $this->assertSame($f['user'], (int) $line->creator->id);
        $this->assertNull($line->procedure);
        $this->assertNull($line->taxCode);
        $this->assertCount(1, Invoice::findOrFail($invoice)->items);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_parents_text_quantity_and_money_rules(): void
    {
        $a = $this->office(61);
        $b = $this->office(62);
        $invoice = $this->invoice($a);
        $foreign = $this->invoice($b);
        foreach (['invoice_id' => $foreign, 'clinic_id' => 9999, 'tax_code_id' => 9999, 'created_by' => 999999, 'procedure_id' => 9999] as $column => $value) {
            $this->reject(fn () => $this->table()->insert($this->row($a, $invoice, [$column => $value])));
        }
        foreach ([
            ['description_snapshot' => ' '], ['description_snapshot' => str_repeat('x', 256)], ['description_snapshot' => "a\0b"],
            ['quantity' => 0, 'line_total_snapshot' => 0], ['quantity' => -1, 'line_total_snapshot' => 0], ['quantity' => 1.00001],
            ['unit_price_snapshot' => -1, 'line_total_snapshot' => 0], ['line_discount_snapshot' => 101, 'line_total_snapshot' => 0],
            ['line_total_snapshot' => 99], ['tax_amount_snapshot' => 5, 'line_total_snapshot' => 105],
            ['unit_price_snapshot' => 100.001, 'line_total_snapshot' => 100.001], ['line_discount_snapshot' => 0.001, 'line_total_snapshot' => 99.999],
        ] as $bad) {
            $this->reject(fn () => $this->table()->insert($this->row($a, $invoice, $bad)));
        }
        foreach (['invoice_id', 'description_snapshot', 'quantity', 'unit_price_snapshot', 'line_total_snapshot', 'created_by'] as $column) {
            $this->reject(fn () => $this->table()->insert($this->row($a, $invoice, [$column => null])));
        }
        $this->assertSame(0, $this->table()->count());

        $tax = DB::table('tax_codes')->insertGetId(['country_code' => 'AF', 'code' => 'T2', 'description' => 'Two', 'rate_percent' => 2, 'effective_from' => '2020-01-01']);
        $this->table()->insert($this->row($a, $invoice, ['tax_code_id' => $tax, 'quantity' => 3, 'line_discount_snapshot' => 50, 'tax_amount_snapshot' => 5, 'line_total_snapshot' => 255]));
        // Half a unit either way is accepted: 0.5 x 2.01 = 1.005 may be rounded to 1.01 by the service.
        foreach ([1.00, 1.01] as $total) {
            $this->table()->insert($this->row($a, $invoice, ['quantity' => 0.5, 'unit_price_snapshot' => 2.01, 'line_total_snapshot' => $total]));
        }
        $this->reject(fn () => $this->table()->insert($this->row($a, $invoice, ['quantity' => 0.5, 'unit_price_snapshot' => 2.01, 'line_total_snapshot' => 1.02])));
        $yen = $this->invoice($a, ['currency_code' => 'JPY']);
        $this->reject(fn () => $this->table()->insert($this->row($a, $yen, ['unit_price_snapshot' => 100.5, 'line_total_snapshot' => 100.5])));
        $this->table()->insert($this->row($a, $yen, ['quantity' => 0.5, 'unit_price_snapshot' => 101, 'line_total_snapshot' => 51]));
        $dinar = $this->invoice($a, ['currency_code' => 'KWD']);
        $this->table()->insert($this->row($a, $dinar, ['unit_price_snapshot' => 1.125, 'line_total_snapshot' => 1.125]));
        $this->assertSame(5, $this->table()->count());
    }

    public function test_lines_change_only_while_the_invoice_is_a_draft(): void
    {
        $f = $this->office(61);
        $invoice = $this->invoice($f);
        $id = $this->table()->insertGetId($this->row($f, $invoice));
        $extra = $this->table()->insertGetId($this->row($f, $invoice));
        $this->table()->where('id', $id)->update(['description_snapshot' => 'Changed', 'quantity' => 2, 'line_total_snapshot' => 200]);
        foreach (['invoice_id' => $this->invoice($f), 'created_at' => '2020-01-01 00:00:00'] as $column => $value) {
            $this->reject(fn () => $this->table()->where('id', $id)->update([$column => $value]));
        }
        $this->assertSame(1, $this->table()->where('id', $extra)->delete());

        DB::table('invoices')->where('id', $invoice)->update(['subtotal_snapshot' => 200, 'grand_total_snapshot' => 200]);
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'issued', 'invoice_no' => 'INV-1', 'issue_date' => '2026-12-19',
            'issued_by' => $f['user'], 'issued_at' => self::NOW, 'issue_locale_code' => 'en', 'issue_time_zone' => 'Asia/Kabul']);
        $this->reject(fn () => $this->table()->insert($this->row($f, $invoice)));
        $this->reject(fn () => $this->table()->where('id', $id)->update(['description_snapshot' => 'Later']));
        $this->reject(fn () => $this->table()->where('id', $id)->delete());
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'void']);
        $this->reject(fn () => $this->table()->where('id', $id)->delete());
        $this->assertSame(1, $this->table()->count());
    }

    public function test_only_a_billable_procedure_is_billed_and_only_once(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $invoice = $this->invoice($f);
        foreach ([
            $this->billed($f, $invoice, $this->procedure($f, 'planned')),
            $this->billed($f, $invoice, $this->procedure($f, 'performed', $f['patient2'])),
            $this->billed($f, $invoice, $this->procedure($f, 'performed', null, '1500.50', 'USD')),
            $this->billed($f, $invoice, $this->procedure($other)),
        ] as $bad) {
            $this->reject(fn () => $this->table()->insert($bad));
        }
        $procedure = $this->procedure($f);
        $this->reject(fn () => $this->table()->insert($this->billed($f, $invoice, $procedure, '1400')));
        $this->reject(fn () => $this->table()->insert(['quantity' => 2, 'line_total_snapshot' => 3001] + $this->billed($f, $invoice, $procedure)));

        $line = $this->table()->insertGetId($this->billed($f, $invoice, $procedure));
        foreach (['description_snapshot' => 'Other', 'quantity' => 2, 'unit_price_snapshot' => 1, 'procedure_id' => null] as $column => $value) {
            $this->reject(fn () => $this->table()->where('id', $line)->update([$column => $value]));
        }
        $this->table()->where('id', $line)->update(['line_discount_snapshot' => 0.5, 'line_total_snapshot' => 1500]);

        $second = $this->invoice($f);
        $this->reject(fn () => $this->table()->insert($this->billed($f, $invoice, $procedure)));
        $this->reject(fn () => $this->table()->insert($this->billed($f, $second, $procedure)));
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'void']);
        $this->table()->insert($this->billed($f, $second, $procedure));
        $signed = $this->procedure($f, 'signed');
        $this->table()->insert($this->billed($f, $second, $signed));
        $this->assertSame(3, $this->table()->count());
    }

    public function test_a_billed_procedure_cannot_be_entered_in_error_until_it_is_freed(): void
    {
        $f = $this->office(61);
        $invoice = $this->invoice($f);
        $removed = $this->procedure($f);
        $voided = $this->procedure($f);
        $void = fn (int $id) => DB::table('session_procedures')->where('id', $id)->update(['status' => 'entered_in_error']);
        $line = $this->table()->insertGetId($this->billed($f, $invoice, $removed));
        $this->table()->insert($this->billed($f, $invoice, $voided));

        $this->reject(fn () => $void($removed));
        $this->table()->where('id', $line)->delete();
        $this->assertSame(1, $void($removed));
        $this->reject(fn () => $void($voided));
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'void']);
        $this->assertSame(1, $void($voided));
    }

    public function test_the_demo_seeder_adds_one_audited_line_with_totals_and_rolls_back_on_audit_failure(): void
    {
        $f = $this->office(61);
        DB::table('clinics')->where('id', 61)->update(['code' => 'DEMO-KABUL']);
        $invoice = $this->invoice($f, ['notes' => 'Demo invoice note (fictional).']);
        DB::unprepared("CREATE TRIGGER fail_item_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'invoice_item.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seed(DemoInvoiceItemSeeder::class);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, $this->table()->count());
            $this->assertEquals(0, DB::table('invoices')->value('grand_total_snapshot'));
        }
        DB::unprepared('DROP TRIGGER fail_item_audit');

        $this->seed(DemoInvoiceItemSeeder::class);
        $this->seed(DemoInvoiceItemSeeder::class);
        $this->assertSame(1, $this->table()->where('invoice_id', $invoice)->count());
        $this->assertSame('100.0000', Invoice::findOrFail($invoice)->grand_total_snapshot);
        $this->assertSame(1, AuditLog::where('action', 'invoice_item.created')->count());
        $this->assertStringContainsString('DemoInvoiceItemSeeder::class,', (string) file_get_contents(base_path('database/seeders/DemoDataSeeder.php')));
    }
}
