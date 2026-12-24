<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Reference\IdentityDocumentTypeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Table 092: database guards added on top of the P01.08 table, the factory and the audited seeder. */
class IdentityDocumentTypeGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
    }

    /** @param array<string, mixed> $override */
    private function row(array $override = []): array
    {
        return $override + ['country_code' => 'AF', 'code' => 'NATIONAL_ID', 'name' => 'National ID', 'optional_format_regex' => null, 'is_active' => 1];
    }

    private function refuse(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the database to refuse the write.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }

    public function test_replay_removes_and_restores_the_guards(): void
    {
        $migration = require database_path('migrations/reference-data/2026_12_22_210000_protect_identity_document_types.php');
        $migration->down();
        DB::table('identity_document_types')->insert($this->row(['code' => 'lower case allowed without guards']));
        DB::table('identity_document_types')->where('code', 'lower case allowed without guards')->delete();

        $migration->up();
        $this->refuse(fn () => DB::table('identity_document_types')->insert($this->row(['code' => 'lower'])));
        $this->assertSame(0, DB::table('identity_document_types')->count());
    }

    public function test_code_name_pattern_and_flag_are_bounded(): void
    {
        $table = DB::table('identity_document_types');
        foreach ([null, '', 'lower', '1ABC', '_ABC', 'A B', 'A.B', "A\0B", str_repeat('A', 41)] as $bad) {
            $this->refuse(fn () => $table->insert($this->row(['code' => $bad])));
        }
        foreach ([null, '', '   ', "A\nB", "A\tB", "A\rB", "A\0B", str_repeat('n', 121)] as $bad) {
            $this->refuse(fn () => $table->insert($this->row(['name' => $bad])));
        }
        foreach (['', str_repeat('x', 201), "a\0b"] as $bad) {
            $this->refuse(fn () => $table->insert($this->row(['optional_format_regex' => $bad])));
        }
        foreach ([null, 2, -1] as $bad) {
            $this->refuse(fn () => $table->insert($this->row(['is_active' => $bad])));
        }
        foreach (['af', 'A', 'AFG', '12'] as $bad) {
            $this->refuse(fn () => $table->insert($this->row(['country_code' => $bad])));
        }
        $this->assertSame(0, $table->count());

        $table->insert($this->row(['code' => 'A'.str_repeat('B', 39), 'name' => str_repeat('ن', 120), 'optional_format_regex' => str_repeat('x', 200)]));
        $table->insert($this->row(['code' => 'ID-2_X', 'is_active' => 0]));
        $this->assertSame(2, $table->count());
        $this->refuse(fn () => DB::table('identity_document_types')->where('code', 'ID-2_X')->update(['name' => '  ']));
        $this->refuse(fn () => DB::table('identity_document_types')->where('code', 'ID-2_X')->update(['is_active' => 3]));
    }

    public function test_identity_is_fixed_and_rows_are_never_deleted_or_replaced(): void
    {
        $id = DB::table('identity_document_types')->insertGetId($this->row());
        $row = fn () => DB::table('identity_document_types')->where('id', $id);

        foreach ([['id' => $id + 10], ['country_code' => 'PK'], ['code' => 'OTHER']] as $change) {
            $this->refuse(fn () => $row()->update($change));
        }
        $this->refuse(fn () => $row()->delete());
        $this->refuse(fn () => DB::table('identity_document_types')->insert($this->row(['id' => $id, 'code' => 'OTHER'])));
        $this->refuse(fn () => DB::statement("INSERT OR REPLACE INTO identity_document_types (country_code, code, name, is_active) VALUES ('AF', 'NATIONAL_ID', 'Replaced', 1)"));
        $this->assertSame('National ID', $row()->value('name'));

        $row()->update(['name' => 'Renamed', 'optional_format_regex' => '\d{5}', 'is_active' => 0]);
        $this->assertSame(['Renamed', '\d{5}', 0], [$row()->value('name'), $row()->value('optional_format_regex'), (int) $row()->value('is_active')]);
    }

    public function test_code_stays_unique_per_country_not_globally(): void
    {
        DB::table('identity_document_types')->insert($this->row());
        DB::table('identity_document_types')->insert($this->row(['country_code' => 'PK']));
        $this->refuse(fn () => DB::table('identity_document_types')->insert($this->row()));
        $this->assertSame(2, DB::table('identity_document_types')->count());
    }

    public function test_reactivation_inside_an_inactive_country_is_refused(): void
    {
        $id = DB::table('identity_document_types')->insertGetId($this->row(['is_active' => 0]));
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => 0]);

        $this->refuse(fn () => DB::table('identity_document_types')->where('id', $id)->update(['is_active' => 1]));
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => 1]);
        DB::table('identity_document_types')->where('id', $id)->update(['is_active' => 1]);
        $this->assertSame(1, (int) DB::table('identity_document_types')->where('id', $id)->value('is_active'));

        // Deactivating inside an inactive country is always allowed.
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => 0]);
        DB::table('identity_document_types')->where('id', $id)->update(['is_active' => 0]);
    }

    public function test_factory_makes_valid_unique_synthetic_types_and_keeps_identity_guarded(): void
    {
        $first = IdentityDocumentType::factory()->forCountry('AF')->create();
        $second = IdentityDocumentType::factory()->forCountry('PK')->inactive()->withPattern('\d{5}')->create();
        IdentityDocumentType::factory()->forCountry('AF')->count(3)->create();

        $this->assertSame(5, IdentityDocumentType::count());
        $this->assertNotSame($first->code, $second->code);
        $this->assertFalse($second->refresh()->is_active);
        $this->assertTrue($second->accepts('12345'));
        $this->assertFalse($second->accepts('1234'));
        $this->assertTrue($first->accepts(null));
        $this->assertNull($first->optional_format_regex);

        $this->expectException(\LogicException::class);
        $first->code = 'CHANGED';
    }

    public function test_seeder_is_idempotent_audited_without_text_and_never_restores_edits(): void
    {
        foreach ([['en', 'English', 'LTR'], ['fa-AF', 'Dari', 'RTL'], ['ps-AF', 'Pashto', 'RTL']] as [$code, $name, $direction]) {
            DB::table('locales')->insertOrIgnore(['code' => $code, 'english_name' => $name, 'text_direction' => $direction, 'is_active' => true]);
        }
        $this->seedTypes();
        $this->seedTypes();

        $this->assertSame(3, DB::table('identity_document_types')->where('country_code', 'AF')->count());
        $this->assertSame(['DRIVING_LICENSE', 'PASSPORT', 'TAZKIRA'], DB::table('identity_document_types')->orderBy('code')->pluck('code')->all());
        $this->assertSame(0, DB::table('identity_document_types')->whereNotNull('optional_format_regex')->count());
        $this->assertSame(0, DB::table('identity_document_types')->where('country_code', '!=', 'AF')->count());

        $translations = AuditLog::where('action', 'identity_document_type_translation.created')->get();
        $this->assertCount(9, $translations);
        foreach ($translations as $translation) {
            $this->assertTrue(app(AuditTrail::class)->verify($translation));
        }
        $logs = AuditLog::where('entity_type', 'identity_document_type')->get();
        $this->assertCount(3, $logs);
        foreach ($logs as $log) {
            $this->assertSame('identity_document_type.created', $log->action);
            $this->assertSame('console', $log->source);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('Passport', $dump);

        // A renamed, deactivated type and a removed translation stay as the owner left them.
        $passport = DB::table('identity_document_types')->where('code', 'PASSPORT')->value('id');
        DB::table('identity_document_types')->where('id', $passport)->update(['name' => 'Travel passport', 'is_active' => 0]);
        DB::table('identity_document_type_translations')->where(['document_type_id' => $passport, 'locale_code' => 'ps-AF'])->update(['deleted_at' => now()]);
        $this->seedTypes();
        $this->assertSame('Travel passport', DB::table('identity_document_types')->where('id', $passport)->value('name'));
        $this->assertSame(0, (int) DB::table('identity_document_types')->where('id', $passport)->value('is_active'));
        $removed = DB::table('identity_document_type_translations')->where(['document_type_id' => $passport, 'locale_code' => 'ps-AF']);
        $this->assertSame(1, $removed->count());
        $this->assertNotNull($removed->value('deleted_at'));
        $this->assertCount(3, AuditLog::where('entity_type', 'identity_document_type')->get());
    }

    public function test_seeder_rolls_back_on_failed_audit_and_does_nothing_outside_local_and_testing(): void
    {
        DB::unprepared("CREATE TRIGGER fail_type_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'identity_document_type.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seedTypes();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('identity_document_types')->count());
            $this->assertSame(0, DB::table('identity_document_type_translations')->count());
        }
        DB::unprepared('DROP TRIGGER fail_type_audit');

        $this->app['env'] = 'production';
        $this->seedTypes();
        $this->assertSame(0, DB::table('identity_document_types')->count());
    }

    private function seedTypes(): void
    {
        app()->call([app(IdentityDocumentTypeSeeder::class), 'run']);
    }
}
