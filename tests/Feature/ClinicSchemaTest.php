<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** P05.01 database rules for clinics and the roles → clinics link. */
class ClinicSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
        ]);
    }

    public function test_eleven_columns_with_expected_nullability(): void
    {
        $columns = collect(Schema::getColumns('clinics'))->keyBy('name');

        $this->assertEqualsCanonicalizing([
            'id', 'code', 'name', 'short_name', 'facility_type', 'ownership_type', 'status',
            'default_locale_code', 'logo_storage_key', 'created_at', 'updated_at',
        ], $columns->keys()->all());

        foreach (['short_name', 'logo_storage_key', 'created_at', 'updated_at'] as $nullable) {
            $this->assertTrue($columns[$nullable]['nullable'], $nullable);
        }
        foreach (['code', 'name', 'facility_type', 'ownership_type', 'status', 'default_locale_code'] as $required) {
            $this->assertFalse($columns[$required]['nullable'], $required);
        }

        $foreign = Schema::getForeignKeys('clinics');
        $this->assertSame(['default_locale_code'], $foreign[0]['columns']);
        $this->assertSame('locales', $foreign[0]['foreign_table']);
        $this->assertTrue(collect(Schema::getIndexes('clinics'))->firstWhere('name', 'clinics_code_unique')['unique']);
    }

    public function test_status_defaults_to_draft_and_invalid_rows_are_rejected(): void
    {
        $this->clinic('KBL-SMILE');
        $this->assertSame('draft', DB::table('clinics')->value('status'));

        $invalid = [
            'duplicate code' => ['code' => 'KBL-SMILE'],
            'lower-case code' => ['code' => 'kbl-smile'],
            'code with space' => ['code' => 'KBL SMILE'],
            'code starting with hyphen' => ['code' => '-KBL'],
            'one-character code' => ['code' => 'K'],
            'blank name' => ['name' => '   '],
            'unknown status' => ['status' => 'open'],
            'unknown facility type' => ['facility_type' => 'spa'],
            'unknown ownership' => ['ownership_type' => 'family'],
            'unknown language' => ['default_locale_code' => 'xx'],
        ];

        foreach ($invalid as $case => $override) {
            try {
                $this->clinic($override['code'] ?? 'NEW-'.strtoupper(substr(md5($case), 0, 6)), $override);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertDatabaseCount('clinics', 1);
    }

    public function test_roles_must_point_at_real_clinics_and_used_clinics_cannot_be_deleted(): void
    {
        $clinic = $this->clinic('KBL-SMILE');

        try {
            $this->role(999);
            $this->fail('A role for a missing clinic was accepted.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->role($clinic);
        $this->expectException(QueryException::class);
        DB::table('clinics')->where('id', $clinic)->delete();
    }

    public function test_a_language_used_by_a_clinic_cannot_be_deleted(): void
    {
        $this->clinic('KBL-SMILE');

        $this->expectException(QueryException::class);
        DB::table('locales')->where('code', 'en')->delete();
    }

    /** @param array<string, mixed> $overrides */
    private function clinic(string $code, array $overrides = []): int
    {
        return DB::table('clinics')->insertGetId([
            'code' => $code,
            'name' => 'Smile Dental',
            'facility_type' => 'dental_clinic',
            'ownership_type' => 'private',
            'default_locale_code' => 'en',
            ...$overrides,
        ]);
    }

    private function role(int $clinicId): void
    {
        DB::table('roles')->insert([
            'clinic_id' => $clinicId, 'code' => 'night_shift', 'name' => 'Night shift', 'scope' => 'clinic', 'is_system' => false,
        ]);
    }
}
