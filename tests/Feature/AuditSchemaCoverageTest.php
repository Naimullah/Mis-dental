<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AuditSchemaCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_new_domains_are_discovered_on_an_empty_sqlite_install(): void
    {
        $schema = [];
        foreach (DB::table('sqlite_master')->where('type', 'table')->where('name', 'not like', 'sqlite_%')->pluck('name') as $table) {
            $columns = DB::select('SELECT name, type, "notnull" AS required, pk FROM pragma_table_info(?)', [$table]);
            $schema[$table] = array_column($columns, null, 'name');
        }
        foreach (['dental_finding_surfaces', 'dentist_time_off', 'stock_transfer_items', 'clinic_websites',
            'website_pages', 'website_page_translations', 'website_posts', 'website_post_translations',
            'website_media', 'website_media_translations', 'website_supported_locales', 'offline_devices',
            'offline_mutations', 'portal_identities', 'patient_portal_accounts', 'online_booking_public_tokens',
            'report_export_jobs'] as $name) {
            $this->assertArrayHasKey($name, $schema);
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame('ok', DB::scalar('PRAGMA integrity_check'));

        if (getenv('DENTAL_REVIEW_SCHEMA') === '1') {
            $this->compareTracker($schema);
        }
    }

    /** Compare literal names only. A matching name is not evidence of semantic equivalence. */
    private function compareTracker(array $schema): void
    {
        $directory = base_path('DentalMIS-Review-2027-01-02');
        $archive = new \ZipArchive;
        $this->assertTrue($archive->open($directory.'/DentalMIS-v5.1-Evidence-Audit.xlsx', \ZipArchive::RDONLY));
        $sheet = simplexml_load_string($archive->getFromName('xl/worksheets/sheet23.xml'), options: LIBXML_NONET);
        $archive->close();
        $crosswalk = [
            'users.clinic_id' => 'Derive through current user_branch_memberships. A single user can have multiple clinic relationships.',
            'users.password_hash' => 'users.password uses the framework hasher. Do not copy or rehash unknown credentials.',
            'users.full_name' => 'users.name',
            'users.user_scope' => 'users.scope',
            'users.preferred_locale_code' => 'users.locale_code',
            'users.mfa_enabled' => 'Use configured two-factor enrollment and confirmation state. Do not import a standalone flag.',
            'audit_logs.user_id' => 'audit_logs.actor_id',
            'audit_logs.event_result' => 'audit_logs.result uses success and failure.',
            'audit_logs.reason' => 'Some actions use audit_log_changes with field reason. No general equivalence.',
            'audit_logs.metadata_json' => 'Review individual audit_log_changes. No catch-all payload.',
            'clinic_settings.default_calendar_code' => 'Branch settings support local_calendar_code. Clinic default policy unresolved.',
            'clinic_settings.default_numbering_system_code' => 'clinic_settings.default_dental_numbering_code applies to dental numbering only. Confirm intended domain.',
            'clinic_branches.country_code' => 'clinic_branches.country_iso2',
            'clinic_branches.default_currency_code' => 'clinic_branches.currency_code',
            'clinic_branches.primary_locale_code' => 'clinic_branches.default_locale_code',
            'clinic_branches.primary_calendar_code' => 'branch_settings.local_calendar_code. Confirm fallback.',
            'clinic_branches.week_start_day' => 'No direct match. Confirm branch override and calendar fallback.',
            'employees.phone_e164' => 'No direct match. Confirm contact owner and permissions before mapping.',
            'patients.preferred_calendar_code' => 'No direct match. Do not infer patient preference from the clinic.',
            'patients.preferred_numbering_system_code' => 'No direct match. Define display preferences separately from dental codes.',
            'inventory_item_units.units_per_base' => 'Local base_units_per_unit is base units per pack. Review direction before import.',
            'tutorial_steps.locale_code' => 'tutorial_step_translations.locale_code',
            'tutorial_steps.title' => 'tutorial_step_translations.title',
            'tutorial_steps.description' => 'tutorial_step_translations.description',
            'tutorial_step_translations.step_id' => 'tutorial_step_translations.tutorial_step_id',
        ];
        $rows = [];
        $tables = [];
        $unmatched = 0;
        $absent = 0;
        foreach ($sheet->sheetData->row as $row) {
            if ((int) $row['r'] <= 3) {
                continue;
            }
            $data = [];
            foreach ($row->c as $cell) {
                $data[] = (string) ($cell->is->t ?? $cell->v);
            }
            [$number, $table, $field] = $data;
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_]+$/D', $table);
            $tables[$table] = true;
            $column = $schema[$table][$field] ?? null;
            $required = $column ? (($column->required || $column->pk) ? 'Required' : 'Optional') : '';
            $state = ! isset($schema[$table]) ? 'Table name absent' : (! $column ? 'Field name absent'
                : ($data[9] === $required ? 'Name and presence match' : 'Check nullability'));
            $unmatched += (int) ! $column;
            $absent += (int) ($state === 'Check nullability');
            $rows[] = [$number, $table, $field, $data[7], $data[9], $column->type ?? '', $required, $column->pk ?? '', $state,
                $column ? '' : ($crosswalk["$table.$field"] ?? 'Unmapped')];
        }
        $this->assertCount(1726, $rows);
        $this->assertCount(219, $tables);
        $file = fopen($directory.'/Fresh-schema-comparison.csv', 'wb');
        fputcsv($file, ['Tracker ID', 'Table', 'Field', 'Proposed type', 'Proposed presence', 'SQLite type', 'SQLite presence', 'PK order', 'Comparison', 'Candidate mapping or review question'], escape: '');
        foreach ($rows as $record) {
            fputcsv($file, $record, escape: '');
        }
        fclose($file);
        fwrite(STDOUT, sprintf("Tracker tables absent %d. Unmatched fields %d. Nullability differences %d.\n",
            count(array_diff_key($tables, $schema)), $unmatched, $absent));
    }
}
