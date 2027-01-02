<?php

namespace Tests\Feature;

use App\Models\Clinics\ClinicTranslation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicTranslationSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
    }

    public function test_factory_makes_rows_keyed_by_clinic_and_language_and_removed_rows_are_hidden(): void
    {
        ClinicTranslation::factory()->forClinic(50, 'fa-AF')->create(['display_name' => 'نام']);
        ClinicTranslation::factory()->forClinic(50, 'ps-AF')->removed()->create();
        ClinicTranslation::factory()->forClinic(51, 'fa-AF')->create();

        $this->assertSame(['fa-AF'], ClinicTranslation::query()->where('clinic_id', 50)->pluck('locale_code')->all());
        $this->assertSame(2, ClinicTranslation::query()->count());
        $this->assertSame(3, DB::table('clinic_translations')->count());
        $this->assertSame('fa-AF', ClinicTranslation::query()->where('clinic_id', 50)->sole()->locale->code);
    }

    public function test_the_key_indexes_and_removal_column_are_in_place(): void
    {
        $columns = collect(DB::select("pragma table_info('clinic_translations')"));
        $key = $columns->where('pk', '>', 0)->sortBy('pk')->pluck('name')->all();
        $indexed = DB::table('sqlite_schema')->where('tbl_name', 'clinic_translations')->where('type', 'index')->pluck('name')->all();
        $triggers = DB::table('sqlite_schema')->where('tbl_name', 'clinic_translations')->where('type', 'trigger')->pluck('name')->all();

        $this->assertSame(['clinic_id', 'locale_code'], array_values($key));
        $this->assertContains('clinic_translations_locale_idx', $indexed);
        $this->assertContains('clinic_translations_identity', $triggers);
        $this->assertTrue($columns->contains('name', 'deleted_at'));
    }

    public function test_a_second_row_for_the_same_clinic_and_language_is_refused_even_after_removal(): void
    {
        ClinicTranslation::factory()->forClinic(50, 'fa-AF')->create();
        $this->refuses(['clinic_id' => 50, 'locale_code' => 'fa-AF', 'display_name' => 'Again']);

        ClinicTranslation::factory()->forClinic(50, 'ps-AF')->removed()->create();
        $this->refuses(['clinic_id' => 50, 'locale_code' => 'ps-AF', 'display_name' => 'Again']);

        DB::table('clinic_translations')->insert(['clinic_id' => 51, 'locale_code' => 'fa-AF', 'display_name' => 'Other clinic']);
        $this->assertSame(3, DB::table('clinic_translations')->count());
    }

    public function test_the_database_refuses_unknown_parents_blank_names_and_oversize_text_on_factory_rows(): void
    {
        $row = ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'display_name' => 'Valid'];
        foreach ([
            [...$row, 'clinic_id' => 99999],
            [...$row, 'locale_code' => 'xx'],
            [...$row, 'display_name' => '   '],
            [...$row, 'display_name' => str_repeat('n', 161)],
            [...$row, 'public_description' => str_repeat('x', 4001)],
        ] as $invalid) {
            $this->refuses($invalid);
        }

        DB::table('clinic_translations')->insert([...$row, 'display_name' => str_repeat('n', 160), 'public_description' => str_repeat('x', 4000)]);
        $this->assertSame(1, DB::table('clinic_translations')->count());
    }

    public function test_a_clinic_or_language_cannot_be_deleted_while_a_translation_uses_it(): void
    {
        ClinicTranslation::factory()->forClinic(50, 'fa-AF')->create();

        foreach (['clinics' => ['id', 50], 'locales' => ['code', 'fa-AF']] as $table => [$column, $value]) {
            try {
                DB::transaction(fn () => DB::table($table)->where($column, $value)->delete());
                $this->fail("Expected {$table} deletion to be refused.");
            } catch (QueryException) {
                $this->assertSame(1, DB::table('clinic_translations')->count());
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function refuses(array $row): void
    {
        $before = DB::table('clinic_translations')->count();
        try {
            DB::transaction(fn () => DB::table('clinic_translations')->insert($row));
            $this->fail('Expected the database to refuse the translation.');
        } catch (QueryException) {
            $this->assertSame($before, DB::table('clinic_translations')->count());
        }
    }
}
