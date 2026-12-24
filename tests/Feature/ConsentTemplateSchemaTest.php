<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Services\Audit\AuditTrail;
use Database\Seeders\ConsentTemplates\ConsentTemplateSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConsentTemplateSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_empty_replay_indexes_factory_and_retention(): void
    {
        $migration = require database_path('migrations/consents/2026_12_16_050000_create_consent_templates_table.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('consent_templates', ['clinic_id', 'id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('consent_templates', ['clinic_id', 'consent_code'], 'unique'));
        $this->assertTrue(Schema::hasIndex('consent_templates', ['clinic_id', 'is_active']));
        $row = ConsentTemplate::factory()->create();
        $this->assertSame($row->clinic_id, $row->clinic->id);
        $this->assertFalse($row->refresh()->is_active);
        $row->delete();
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_database_enforces_tenant_identity_and_field_bounds(): void
    {
        $this->ensureClinic(41);
        $this->ensureClinic(42);
        $valid = ['clinic_id' => 41, 'consent_code' => 'TEST', 'consent_type' => 'GENERAL'];
        $table = DB::table('consent_templates');
        foreach (['consent_code', 'consent_type'] as $field) {
            foreach ([null, '', ' ', 'BAD CODE', "A\0B", str_repeat('T', 41)] as $value) {
                $this->reject(fn () => $table->insert([$field => $value] + $valid));
            }
        }
        foreach ([['clinic_id' => null], ['clinic_id' => 999], ['is_active' => 2], ['is_active' => null]] as $bad) {
            $this->reject(fn () => $table->insert($bad + $valid));
        }
        $id = $table->insertGetId($valid);
        $this->assertFalse(ConsentTemplate::forClinic(41)->sole()->is_active);
        $this->reject(fn () => $table->insert($valid));
        $this->reject(fn () => $table->update(['id' => 123]));
        $this->reject(fn () => $table->update(['clinic_id' => 42]));
        $this->reject(fn () => $table->update(['consent_code' => 'OTHER']));
        $this->reject(fn () => DB::table('clinics')->where('id', 41)->delete());
        $this->reject(fn () => $table->delete());
        $this->reject(fn () => DB::statement("INSERT OR REPLACE INTO consent_templates
            (id,clinic_id,consent_code,consent_type) VALUES (?,42,'NEW','OTHER')", [$id]));
        $table->insert(['clinic_id' => 42] + $valid);
        $this->assertGreaterThan($id, ConsentTemplate::forClinic(42)->sole()->id);
        $this->assertSame($id, ConsentTemplate::forClinic(41)->sole()->id);
    }

    public function test_archive_reserves_code_and_restore_is_inactive(): void
    {
        $row = ConsentTemplate::factory()->create(['is_active' => true]);
        $query = ConsentTemplate::forClinic($row->clinic_id);
        $this->reject(fn () => (clone $query)->delete());
        $row->update(['is_active' => false]);
        $row->delete();
        $this->assertSoftDeleted($row);
        $this->reject(fn () => DB::table('consent_templates')->insert($row->only('clinic_id', 'consent_code', 'consent_type')));
        $this->reject(fn () => (clone $query)->onlyTrashed()->update(['deleted_at' => null, 'is_active' => true]));
        $row->restore();
        $this->assertFalse($query->sole()->is_active);
    }

    public function test_seed_is_clinic_specific_repeatable_and_signed(): void
    {
        $this->ensureClinic(41);
        $this->ensureClinic(42);
        $this->seedClinic(41);
        $this->assertSame(0, ConsentTemplate::forClinic(42)->count());
        $templates = ConsentTemplate::forClinic(41)->get();
        $this->assertCount(8, $templates);
        $this->assertTrue($templates->where('is_active', true)->isEmpty());
        $this->assertEquals([
            'GENERAL_TREATMENT' => 'GENERAL', 'TOOTH_EXTRACTION' => 'SURGICAL',
            'ROOT_CANAL' => 'ENDODONTIC', 'DENTAL_IMPLANT' => 'IMPLANT',
            'ORTHODONTIC_TREATMENT' => 'ORTHODONTIC', 'LOCAL_ANESTHESIA' => 'ANESTHESIA',
            'DENTAL_RADIOGRAPHY' => 'RADIOGRAPHY', 'CLINICAL_PHOTOGRAPHY' => 'PHOTOGRAPHY',
        ], $templates->pluck('consent_type', 'consent_code')->all());
        $templates[0]->update(['consent_type' => 'CUSTOM', 'is_active' => true]);
        $templates[1]->delete();
        $this->seedClinic(41);
        $this->assertSame('CUSTOM', $templates[0]->refresh()->consent_type);
        $this->assertTrue($templates[0]->is_active);
        $this->assertSoftDeleted($templates[1]);
        $this->assertSame(8, ConsentTemplate::forClinic(41)->withTrashed()->count());
        $logs = AuditLog::where('action', 'consent_template.created')->get();
        $this->assertEqualsCanonicalizing($templates->modelKeys(), $logs->pluck('entity_id')->all());
        foreach ($logs as $log) {
            $this->assertSame(41, $log->clinic_id);
            $this->assertSame('clinic', $log->scope);
            $this->assertSame('console', $log->source);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->seedClinic(42);
        $this->assertSame(8, ConsentTemplate::forClinic(42)->count());
    }

    public function test_seed_rejects_missing_clinic(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->seedClinic(999);
    }

    public function test_seed_batch_and_audits_roll_back_together(): void
    {
        $this->ensureClinic(41);
        DB::unprepared("CREATE TRIGGER fail_template_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'consent_template.created' AND (SELECT COUNT(*) FROM consent_templates) = 2
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->reject(fn () => $this->seedClinic(41));
        $this->assertDatabaseCount('consent_templates', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'consent_template.created']);
    }

    private function seedClinic(int $id): void
    {
        app(ConsentTemplateSeeder::class)->setContainer(app())(['clinicId' => $id]);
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
}
