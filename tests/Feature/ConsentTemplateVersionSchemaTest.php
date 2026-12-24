<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\ConsentTemplates\ConsentTemplateSeeder;
use Database\Seeders\ConsentTemplates\ConsentTemplateVersionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConsentTemplateVersionSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** @return array<string, mixed> */
    private function row(ConsentTemplate $template, array $override = []): array
    {
        $creator = DB::table('users')->value('id') ?? User::factory()->create()->id;

        return $override + [
            'clinic_id' => $template->clinic_id, 'template_id' => $template->id, 'locale_code' => 'en',
            'version_code' => 'V1', 'text_hash' => str_repeat('a', 64), 'content_storage_key' => 'consent-templates/test/v1.txt',
            'effective_from' => '2026-01-01', 'effective_to' => null, 'created_by' => $creator,
        ];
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

    private function template(int $clinic = 41): ConsentTemplate
    {
        $this->ensureClinic($clinic);

        return ConsentTemplate::factory()->create(['clinic_id' => $clinic]);
    }

    public function test_replay_indexes_factory_hidden_key_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/consents/2026_12_16_060000_create_consent_template_versions_table.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('consent_template_versions', ['clinic_id', 'template_id', 'locale_code', 'version_code'], 'unique'));
        $this->assertTrue(Schema::hasIndex('consent_template_versions', ['clinic_id', 'id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('consent_template_versions', ['clinic_id', 'template_id', 'locale_code']));
        $this->assertTrue(Schema::hasIndex('consent_template_versions', ['locale_code']));
        $this->assertTrue(Schema::hasIndex('consent_template_versions', ['created_by']));

        $this->ensureClinic(41);
        $template = ConsentTemplate::factory()->create(['clinic_id' => 41]);
        $version = ConsentTemplateVersion::factory()->forTemplate($template)->create();
        $this->assertSame(41, (int) $version->clinic_id);
        $this->assertSame($template->id, $version->template->id);
        $this->assertSame('2026-01-01', $version->refresh()->effective_from->format('Y-m-d'));
        $this->assertArrayNotHasKey('content_storage_key', $version->toArray());
        $this->assertStringNotContainsString('consent-templates', $version->toJson());
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_references_are_restrictive_and_tenant_safe(): void
    {
        $a = $this->template(41);
        $b = $this->template(42);
        $table = DB::table('consent_template_versions');
        $this->reject(fn () => $table->insert($this->row($a, ['clinic_id' => 42])));
        $this->reject(fn () => $table->insert($this->row($b, ['clinic_id' => 41])));
        $this->reject(fn () => $table->insert($this->row($a, ['template_id' => 9999])));
        $this->reject(fn () => $table->insert($this->row($a, ['clinic_id' => 9999])));
        $this->reject(fn () => $table->insert($this->row($a, ['locale_code' => 'zz'])));
        $this->reject(fn () => $table->insert($this->row($a, ['created_by' => 999999])));
        $this->reject(fn () => $table->insert($this->row($a, ['created_by' => null])));
        $table->insert($this->row($a));

        $this->reject(fn () => DB::table('locales')->where('code', 'en')->delete());
        $this->reject(fn () => DB::table('users')->where('id', DB::table('consent_template_versions')->value('created_by'))->delete());
        $this->reject(fn () => DB::table('consent_templates')->where('id', $a->id)->delete());
        $this->assertSame(1, DB::table('consent_template_versions')->count());
    }

    public function test_field_bounds_and_real_dates_are_enforced(): void
    {
        $template = $this->template();
        $table = DB::table('consent_template_versions');
        foreach (['', ' ', 'v1', 'V 1', '-V1', "V\0", str_repeat('V', 41), null] as $bad) {
            $this->reject(fn () => $table->insert($this->row($template, ['version_code' => $bad])));
        }
        foreach ([null, '', str_repeat('a', 63), str_repeat('a', 65), str_repeat('A', 64), str_repeat('g', 64)] as $bad) {
            $this->reject(fn () => $table->insert($this->row($template, ['version_code' => 'V2', 'text_hash' => $bad])));
        }
        foreach ([null, '', '/abs.txt', '../x.txt', 'a/../x', 'a//b', 'a/b/', 'http://x.example/a', 'a b.txt', "a\0b", str_repeat('k', 501), 'C:\\x'] as $bad) {
            $this->reject(fn () => $table->insert($this->row($template, ['version_code' => 'V3', 'content_storage_key' => $bad])));
        }
        foreach ([null, '', '05/01/2026', '2026-02-30', '2026-13-01', '2026-1-1', 20260101] as $bad) {
            $this->reject(fn () => $table->insert($this->row($template, ['version_code' => 'V4', 'effective_from' => $bad])));
        }
        foreach (['', '2025-12-31', '2026-02-30', '31/12/2026'] as $bad) {
            $this->reject(fn () => $table->insert($this->row($template, ['version_code' => 'V5', 'effective_to' => $bad])));
        }
        $this->assertSame(0, $table->count());
        $table->insert($this->row($template, ['version_code' => 'V1.2-RC_1', 'content_storage_key' => 'consent-templates/41/1/en/V1.2-RC_1.txt', 'effective_to' => '2026-01-01']));
        $this->assertSame(1, $table->count());
    }

    public function test_identity_wording_and_creation_facts_are_fixed_and_rows_are_never_deleted(): void
    {
        $a = $this->template(41);
        $this->template(42);
        $id = DB::table('consent_template_versions')->insertGetId($this->row($a));
        $creator = DB::table('consent_template_versions')->value('created_by');
        $other = User::factory()->create()->id;
        $row = DB::table('consent_template_versions')->where('id', $id);

        foreach ([
            ['id' => $id + 10], ['clinic_id' => 42], ['template_id' => $a->id + 1], ['locale_code' => 'fa-AF'],
            ['version_code' => 'V9'], ['text_hash' => str_repeat('b', 64)], ['content_storage_key' => 'consent-templates/other.txt'],
            ['effective_from' => '2026-01-02'], ['created_by' => $other], ['created_at' => '2020-01-01 00:00:00'],
        ] as $change) {
            $this->reject(fn () => $row->update($change));
        }
        $this->reject(fn () => $row->delete());
        $this->reject(fn () => DB::table('consent_template_versions')->insert($this->row($a, ['id' => $id])));
        $this->reject(fn () => DB::statement('INSERT OR REPLACE INTO consent_template_versions (id, clinic_id, template_id, locale_code, version_code, text_hash, content_storage_key, effective_from, created_by) VALUES (?, 41, ?, ?, ?, ?, ?, ?, ?)', [$id, $a->id, 'en', 'V1', str_repeat('c', 64), 'k/x', '2026-05-05', $creator]));
        $this->assertSame(str_repeat('a', 64), $row->value('text_hash'));
        $this->assertSame(1, DB::table('consent_template_versions')->count());
    }

    public function test_ending_a_version_is_allowed_once_and_never_rewrites_the_past(): void
    {
        $template = $this->template();
        $table = fn () => DB::table('consent_template_versions');
        $old = $table()->insertGetId($this->row($template));
        $updater = User::factory()->create()->id;

        $this->reject(fn () => $table()->where('id', $old)->update(['effective_to' => '2026-06-01', 'updated_by' => $updater]));
        $this->assertNull($table()->where('id', $old)->value('effective_to'));
        $this->reject(fn () => $table()->where('id', $old)->update(['effective_to' => '2026-01-01']));

        $end = now()->utc()->addDays(30)->format('Y-m-d');
        $table()->where('id', $old)->update(['effective_to' => $end, 'updated_by' => $updater, 'updated_at' => now()]);
        $this->assertSame($end, $table()->where('id', $old)->value('effective_to'));
        $this->reject(fn () => $table()->where('id', $old)->update(['effective_to' => now()->utc()->addDays(40)->format('Y-m-d')]));
        $this->reject(fn () => $table()->where('id', $old)->update(['effective_to' => null]));

        $future = $table()->insertGetId($this->row($template, ['version_code' => 'V2', 'effective_from' => '2999-01-01']));

        $table()->where('id', $future)->update(['effective_to' => '2999-01-01']);
        $this->assertSame('2999-01-01', $table()->where('id', $future)->value('effective_to'));
    }

    public function test_periods_of_one_template_and_locale_never_overlap(): void
    {
        $a = $this->template(41);
        $b = $this->template(42);
        DB::table('locales')->insert(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        $table = DB::table('consent_template_versions');
        $table->insert($this->row($a, ['effective_from' => '2026-01-01', 'effective_to' => '2026-04-01']));
        $overlaps = [
            ['effective_from' => '2026-03-31', 'effective_to' => null], ['effective_from' => '2025-12-01', 'effective_to' => '2026-01-02'],
            ['effective_from' => '2026-02-01', 'effective_to' => '2026-03-01'], ['effective_from' => '2025-01-01', 'effective_to' => '2027-01-01'],
        ];
        foreach ($overlaps as $n => $period) {
            $this->reject(fn () => $table->insert($this->row($a, ['version_code' => 'X'.$n] + $period)));
        }
        $table->insert($this->row($a, ['version_code' => 'V2', 'effective_from' => '2026-04-01']));
        $this->reject(fn () => $table->insert($this->row($a, ['version_code' => 'V3', 'effective_from' => '2027-01-01'])));
        $this->assertSame(2, $table->count());

        $table->insert($this->row($a, ['version_code' => 'V1', 'locale_code' => 'fa-AF', 'effective_from' => '2026-02-01']));
        $table->insert($this->row($b, ['version_code' => 'V1', 'effective_from' => '2026-02-01']));
        $table->insert($this->row($b, ['version_code' => 'W9', 'effective_from' => '2027-06-01', 'effective_to' => '2027-06-01']));
        $table->insert($this->row($b, ['version_code' => 'W8', 'effective_from' => '2027-06-01', 'effective_to' => '2027-06-01']));
        $this->assertSame(6, $table->count());
    }

    public function test_archived_templates_take_no_new_versions(): void
    {
        $template = $this->template();
        $template->delete();
        $this->reject(fn () => DB::table('consent_template_versions')->insert($this->row($template)));
    }

    public function test_seeder_is_idempotent_audited_without_text_or_key_and_cleans_up(): void
    {
        Storage::fake('local');
        $this->ensureClinic(41);
        DB::table('locales')->insertOrIgnore([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'xx', 'english_name' => 'Inactive', 'text_direction' => 'LTR', 'is_active' => false],
        ]);
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        $admin = User::factory()->create();
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now(), 'assigned_by' => $admin->id]);

        $this->callSeeder(ConsentTemplateVersionSeeder::class, 41);
        $this->assertSame(0, DB::table('consent_template_versions')->count());

        $this->callSeeder(ConsentTemplateSeeder::class, 41);
        $this->callSeeder(ConsentTemplateVersionSeeder::class, 41);
        $templates = DB::table('consent_templates')->where('clinic_id', 41)->count();
        $this->assertSame($templates * 2, DB::table('consent_template_versions')->count());
        $this->callSeeder(ConsentTemplateVersionSeeder::class, 41);
        $this->assertSame($templates * 2, DB::table('consent_template_versions')->count());

        $version = ConsentTemplateVersion::query()->orderBy('id')->first()->makeVisible('content_storage_key');
        $text = Storage::disk('local')->get($version->content_storage_key);
        $this->assertSame(hash('sha256', $text), $version->text_hash);
        $this->assertStringContainsString('SYNTHETIC PLACEHOLDER', $text);
        $this->assertSame($admin->id, (int) $version->created_by);

        $logs = AuditLog::where('entity_type', 'consent_template_version')->get();
        $this->assertCount($templates * 2, $logs);
        foreach ($logs as $log) {
            $this->assertSame('consent_template_version.created', $log->action);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('consent-templates/', $dump);
        $this->assertStringNotContainsString('SYNTHETIC', $dump);
    }

    public function test_seeder_rolls_back_database_and_files_on_failed_audit_and_refuses_production(): void
    {
        Storage::fake('local');
        $this->ensureClinic(41);
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        $admin = User::factory()->create();
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now(), 'assigned_by' => $admin->id]);
        $this->callSeeder(ConsentTemplateSeeder::class, 41);

        DB::unprepared("CREATE TRIGGER fail_version_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'consent_template_version.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder(ConsentTemplateVersionSeeder::class, 41);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('consent_template_versions')->count());
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
        DB::unprepared('DROP TRIGGER fail_version_audit');

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        $this->callSeeder(ConsentTemplateVersionSeeder::class, 41);
    }

    private function callSeeder(string $seeder, int $clinicId): void
    {
        app()->call([app($seeder), 'run'], ['clinicId' => $clinicId]);
    }
}
