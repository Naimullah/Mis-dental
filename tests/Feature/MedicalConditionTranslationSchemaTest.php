<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\MedicalConditions\MedicalConditionTranslation;
use App\Services\Audit\AuditTrail;
use Database\Seeders\LocaleSeeder;
use Database\Seeders\MedicalConditions\MedicalConditionSeeder;
use Database\Seeders\MedicalConditions\MedicalConditionTranslationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MedicalConditionTranslationSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LocaleSeeder::class);
    }

    public function test_empty_replay_columns_composite_key_and_populated_rollback_guard(): void
    {
        $migration = require database_path('migrations/medical-conditions/2026_12_16_000100_create_medical_condition_translations_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('medical_condition_translations'));
        $migration->up();
        $this->assertSame(['condition_id', 'locale_code', 'display_name', 'description', 'deleted_at'],
            Schema::getColumnListing('medical_condition_translations'));
        $pk = collect(DB::select('PRAGMA table_info(medical_condition_translations)'))
            ->where('pk', '>', 0)->sortBy('pk')->pluck('name')->all();
        $this->assertSame(['condition_id', 'locale_code'], $pk);

        $translation = MedicalConditionTranslation::factory()->create();
        $this->assertSame('en', $translation->locale_code);
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_unknown_references_and_duplicates_are_rejected(): void
    {
        $condition = MedicalCondition::factory()->create();
        $row = ['condition_id' => $condition->id, 'locale_code' => 'en', 'display_name' => 'Example'];
        DB::table('medical_condition_translations')->insert($row);
        $this->reject(fn () => DB::table('medical_condition_translations')->insert($row));
        $this->reject(fn () => DB::table('medical_condition_translations')->insert(
            ['display_name' => 'Other'] + $row));
        $this->reject(fn () => DB::statement(
            "INSERT OR REPLACE INTO medical_condition_translations(condition_id, locale_code, display_name) VALUES (?, 'en', 'Swap')",
            [$condition->id]));
        foreach ([
            ['display_name' => null], ['display_name' => ''], ['display_name' => " \t"],
            ['display_name' => ' padded'], ['display_name' => str_repeat('Y', 161)],
            ['display_name' => "Bad\0name"], ['description' => ''], ['description' => str_repeat('Z', 5001)],
            ['locale_code' => 'xx'], ['condition_id' => 999999], ['condition_id' => null], ['locale_code' => null],
        ] as $invalid) {
            $this->reject(fn () => DB::table('medical_condition_translations')->insert(
                $invalid + ['condition_id' => $condition->id, 'locale_code' => 'fa-AF', 'display_name' => 'Valid']));
        }
        $this->assertDatabaseCount('medical_condition_translations', 1);
        DB::table('medical_condition_translations')->insert(
            ['locale_code' => 'fa-AF', 'display_name' => str_repeat('ی', 160), 'description' => 'Text'] + $row);
        $this->assertDatabaseCount('medical_condition_translations', 2);
    }

    public function test_identity_is_retained_rows_are_never_deleted_and_parent_is_protected(): void
    {
        $translation = MedicalConditionTranslation::factory()->create();
        $key = ['condition_id' => $translation->condition_id, 'locale_code' => 'en'];
        $row = DB::table('medical_condition_translations')->where($key);
        $this->reject(fn () => $row->update(['locale_code' => 'fa-AF']));
        $other = MedicalCondition::factory()->create();
        $this->reject(fn () => $row->update(['condition_id' => $other->id]));
        $this->reject(fn () => $row->delete());
        $this->reject(fn () => DB::table('medical_conditions')->where('id', $translation->condition_id)->delete());
        $this->reject(fn () => DB::table('locales')->where('code', 'en')->delete());

        $row->update(['display_name' => 'Updated']);
        $row->update(['deleted_at' => now()]);
        $this->assertSame(0, MedicalConditionTranslation::count());
        $this->assertSame(1, MedicalConditionTranslation::onlyTrashed()->count());
        $row->update(['deleted_at' => null]);
        $this->assertSame('Updated', MedicalConditionTranslation::sole()->display_name);
        $this->assertSame($translation->condition_id, MedicalConditionTranslation::sole()->condition->getKey());
    }

    public function test_seed_stages_only_for_inactive_conditions_is_repeatable_and_audited(): void
    {
        $this->seed(MedicalConditionSeeder::class);
        $this->seed(MedicalConditionTranslationSeeder::class);
        $this->assertDatabaseCount('medical_condition_translations', 12);
        $asthma = MedicalCondition::where('code', 'ASTHMA')->firstOrFail();
        DB::table('medical_condition_translations')->where(['condition_id' => $asthma->id, 'locale_code' => 'en'])
            ->update(['display_name' => 'Reviewed label']);
        $this->seed(MedicalConditionTranslationSeeder::class);
        $this->assertDatabaseCount('medical_condition_translations', 12);
        $this->assertSame('Reviewed label', DB::table('medical_condition_translations')
            ->where(['condition_id' => $asthma->id, 'locale_code' => 'en'])->value('display_name'));
        $logs = AuditLog::where('action', 'medical_condition_translation.created')->get();
        $this->assertCount(12, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_active_conditions_are_not_staged_and_failed_audit_rolls_back(): void
    {
        $this->seed(MedicalConditionSeeder::class);
        MedicalCondition::where('code', 'DIABETES')->update(['is_active' => true]);
        $this->seed(MedicalConditionTranslationSeeder::class);
        $this->assertDatabaseCount('medical_condition_translations', 9);

    }

    public function test_seed_rolls_back_on_failed_audit(): void
    {
        $this->seed(MedicalConditionSeeder::class);
        DB::unprepared("CREATE TRIGGER fail_translation_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'medical_condition_translation.created'
                AND (SELECT COUNT(*) FROM medical_condition_translations) = 2
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->reject(fn () => app(MedicalConditionTranslationSeeder::class)->run(app(AuditTrail::class)));
        $this->assertDatabaseCount('medical_condition_translations', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'medical_condition_translation.created']);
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
