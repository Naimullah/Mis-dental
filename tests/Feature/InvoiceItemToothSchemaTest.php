<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\Finance\InvoiceItem;
use App\Models\Finance\InvoiceItemTooth;
use App\Models\TreatmentPlans\TreatmentSession;
use Database\Seeders\Finance\DemoInvoiceItemToothSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class InvoiceItemToothSchemaTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const NOW = '2026-12-19 04:00:00';

    private const PATH = 'database/migrations/finance/2026_12_21_140000_create_invoice_item_teeth_table.php';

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
        DB::table('currencies')->updateOrInsert(['code' => 'AFN'], ['english_name' => 'AFN', 'minor_units' => 2, 'is_active' => true]);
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
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function line(array $f, int $invoice, array $override = []): int
    {
        return DB::table('invoice_items')->insertGetId($override + ['clinic_id' => $f['clinic'], 'invoice_id' => $invoice,
            'description_snapshot' => 'Demo consultation (fictional).', 'quantity' => 1, 'unit_price_snapshot' => 100, 'line_total_snapshot' => 100,
            'created_by' => $f['user'], 'created_at' => self::NOW, 'updated_at' => self::NOW]);
    }

    /** @param array<string, int> $f */
    private function procedureLine(array $f, int $invoice): int
    {
        $session = TreatmentSession::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'plan_id' => null, 'created_by' => $f['user']])->moved(['in_progress'], $f['user'])->create();
        $id = DB::table('session_procedures')->insertGetId(['clinic_id' => $f['clinic'], 'session_id' => $session->id,
            'clinic_service_id' => ClinicService::factory()->create(['clinic_id' => $f['clinic']])->id, 'actual_fee' => '100', 'currency_code' => 'AFN',
            'performed_at' => self::NOW, 'status' => 'planned', 'created_by' => $f['user'], 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        DB::table('session_procedures')->where('id', $id)->update(['status' => 'performed']);

        return $this->line($f, $invoice, ['procedure_id' => $id]);
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function link(array $f, int $line, string $code = '16', array $override = []): void
    {
        DB::table('invoice_item_teeth')->insert($override + ['invoice_item_id' => $line, 'tooth_id' => $this->tooth($code), 'clinic_id' => $f['clinic'],
            'created_by' => $f['user'], 'created_at' => self::NOW]);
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

    public function test_links_model_factory_indexes_and_populated_rollback_refusal(): void
    {
        $f = $this->office(61);
        $line = $this->line($f, $this->invoice($f));
        $migration = require base_path(self::PATH);
        $migration->down();
        $this->assertFalse(Schema::hasTable('invoice_item_teeth'));
        $migration->up();

        $this->link($f, $line, '16');
        InvoiceItemTooth::factory()->state(['clinic_id' => 61, 'invoice_item_id' => $line, 'tooth_id' => $this->tooth('55'), 'created_by' => $f['user']])->create();
        $teeth = InvoiceItem::findOrFail($line)->teeth()->with('tooth')->get();
        $this->assertEqualsCanonicalizing(['16', '55'], $teeth->pluck('tooth.tooth_code')->all());
        $this->assertSame($line, (int) $teeth->first()->item->id);
        $this->assertSame($f['user'], (int) $teeth->first()->creator->id);
        $indexes = collect(Schema::getIndexes('invoice_item_teeth'))->pluck('name')->all();
        foreach (['invoice_item_teeth_tooth', 'invoice_item_teeth_clinic_item', 'invoice_item_teeth_created_by'] as $index) {
            $this->assertContains($index, $indexes);
        }

        try {
            $teeth->first()->delete();
            $this->fail('Expected the model to refuse deletion.');
        } catch (LogicException) {
            $this->assertSame(2, DB::table('invoice_item_teeth')->count());
        }
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_only_a_manual_line_takes_each_tooth_once_within_its_clinic(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $invoice = $this->invoice($f);
        $line = $this->line($f, $invoice);
        $billed = $this->procedureLine($f, $invoice);
        $foreign = $this->line($other, $this->invoice($other));
        $this->link($f, $line);

        $this->reject(fn () => $this->link($f, $line));
        $this->reject(fn () => $this->link($f, $billed, '11'));
        $this->reject(fn () => $this->link($f, $foreign, '11'));
        $this->reject(fn () => $this->link($f, 999999, '11'));
        $this->reject(fn () => $this->link($f, $line, '11', ['tooth_id' => 999999]));
        $this->reject(fn () => $this->link($f, $line, '11', ['clinic_id' => 62]));
        $this->reject(fn () => $this->link($f, $line, '11', ['created_by' => 999999]));
        $this->reject(fn () => $this->link($f, $line, '11', ['created_at' => '2026-12-19']));
        $this->assertSame(1, DB::table('invoice_item_teeth')->count());
    }

    public function test_links_are_never_edited_block_line_removal_and_freeze_after_draft(): void
    {
        $f = $this->office(61);
        $invoice = $this->invoice($f);
        $line = $this->line($f, $invoice);
        $this->link($f, $line);
        $links = fn () => DB::table('invoice_item_teeth')->where('invoice_item_id', $line);

        $this->reject(fn () => $links()->update(['tooth_id' => $this->tooth('11')]));
        $this->reject(fn () => DB::table('invoice_items')->where('id', $line)->delete());
        $this->assertSame(1, $links()->delete());
        $this->link($f, $line);

        DB::table('invoices')->where('id', $invoice)->update(['status' => 'void']);
        $this->reject(fn () => $links()->delete());
        $this->reject(fn () => $this->link($f, $line, '11'));
        $this->assertSame(1, $links()->count());
    }

    public function test_the_demo_seeder_adds_one_audited_tooth_and_rolls_back_on_audit_failure(): void
    {
        $f = $this->office(61);
        DB::table('clinics')->where('id', 61)->update(['code' => 'DEMO-KABUL']);
        $line = $this->line($f, $this->invoice($f));
        DB::unprepared("CREATE TRIGGER fail_tooth_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'invoice_item_tooth.added' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seed(DemoInvoiceItemToothSeeder::class);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('invoice_item_teeth')->count());
        }
        DB::unprepared('DROP TRIGGER fail_tooth_audit');

        $this->seed(DemoInvoiceItemToothSeeder::class);
        $this->seed(DemoInvoiceItemToothSeeder::class);
        $this->assertSame([$this->tooth('16')], DB::table('invoice_item_teeth')->where('invoice_item_id', $line)->pluck('tooth_id')->all());
        $this->assertSame(1, AuditLog::where('action', 'invoice_item_tooth.added')->count());
        $this->assertStringContainsString('DemoInvoiceItemToothSeeder::class,', (string) file_get_contents(base_path('database/seeders/DemoDataSeeder.php')));
    }
}
