<?php

namespace Tests\Feature;

use App\Models\Teeth\ToothSurface;
use App\Models\Users\User;
use Database\Seeders\ToothSurfaceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DentalCatalogWriteTest extends TestCase
{
    use RefreshDatabase;

    private const SURFACES = '/platform/master-data/tooth-surfaces';

    private const SYSTEMS = '/platform/master-data/tooth-numbering-systems';

    private const TEETH = '/platform/master-data/teeth';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        foreach (['en', 'fa-AF', 'ps-AF'] as $locale) {
            DB::table('locales')->insert(['code' => $locale, 'english_name' => $locale,
                'text_direction' => $locale === 'en' ? 'LTR' : 'RTL', 'is_active' => true]);
        }
    }

    public function test_surface_workflow_translation_and_identity(): void
    {
        $this->seed(ToothSurfaceSeeder::class);
        $this->seed(ToothSurfaceSeeder::class);
        $this->assertDatabaseCount('tooth_surfaces', 8);
        $this->assertDatabaseCount('tooth_surface_translations', 24);
        $this->post(self::SURFACES, ['code' => 'TEST', 'name' => 'Example'])->assertRedirect()->assertSessionHasNoErrors();
        $id = ToothSurface::where('code', 'TEST')->sole()->id;
        $url = self::SURFACES.'/'.$id;
        $this->postJson(self::SURFACES, ['code' => 'TEST', 'name' => 'Again'])->assertJsonValidationErrors('code');
        $this->put($url, ['name' => 'Updated'])->assertSessionHasNoErrors();
        $this->putJson($url, ['code' => 'ALT', 'name' => 'Renamed'])->assertJsonValidationErrors('code');
        $this->put($url.'/translations/fa-AF', ['display_name' => 'نام'])->assertSessionHasNoErrors();
        $this->putJson($url.'/translations/fa-AF', ['display_name' => 'Duplicate', 'expected_name' => ''])->assertJsonValidationErrors('display_name');
        $this->put($url.'/translations/fa-AF', ['display_name' => 'دیگر', 'expected_name' => 'نام'])->assertSessionHasNoErrors();
        $this->get(self::SURFACES.'?q=دیگر')->assertInertia(fn ($page) => $page->has('surfaces.data', 1));
        $this->delete($url.'/translations/fa-AF')->assertSessionHasNoErrors();
        $this->get(self::SURFACES.'?q=Updated')->assertInertia(fn ($page) => $page->where('surfaces.data.0.name', 'Updated')
            ->where('surfaces.data.0.localized_name', null));
        foreach (['created', 'updated', 'translation_created', 'translation_updated', 'translation_removed'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'tooth_surface.'.$event]);
        }
        ToothSurface::factory()->count(3)->create();
        $this->get(self::SURFACES.'?page=2')->assertInertia(fn ($page) => $page->has('surfaces.data', 2));
        $this->expectException(QueryException::class);
        DB::table('tooth_surfaces')->where('id', $id)->delete();
    }

    public function test_numbering_stays_inactive_until_complete_and_mapping_is_immutable(): void
    {
        $this->post(self::SYSTEMS.'/create', ['code' => 'local', 'name' => 'Local'])->assertSessionHasNoErrors();
        $url = self::SYSTEMS.'/local/mappings';
        $id = DB::table('teeth')->where('tooth_code', '11')->value('id');
        $this->post($url, ['tooth_id' => $id, 'display_code' => 'A'])->assertSessionHasNoErrors();
        $this->postJson($url, ['tooth_id' => $id, 'display_code' => 'B'])->assertUnprocessable();
        $this->patchJson(self::SYSTEMS.'/local/status', ['is_active' => true])->assertUnprocessable();
        foreach (DB::table('teeth')->where('id', '<>', $id)->pluck('id') as $other) {
            $this->post($url, ['tooth_id' => $other, 'display_code' => 'T'.$other])->assertSessionHasNoErrors();
        }
        $this->patch(self::SYSTEMS.'/local/status', ['is_active' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('tooth_numbering_systems', ['code' => 'local', 'is_active' => true]);
        $this->put(self::TEETH.'/'.$id.'/name', ['name' => 'Updated name'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('teeth', ['id' => $id, 'tooth_name' => 'Updated name', 'tooth_code' => '11']);
        $this->postJson(self::TEETH.'/complete', ['tooth_code' => '11', 'name' => 'Duplicate'])->assertUnprocessable();
        $this->postJson(self::TEETH.'/complete', ['tooth_code' => '99', 'name' => 'Invalid'])->assertUnprocessable();
        foreach (['tooth_numbering_system.created', 'tooth_number_mapping.created', 'tooth.renamed'] as $action) {
            $this->assertDatabaseHas('audit_logs', compact('action'));
        }
    }

    public function test_missing_fdi_identity_is_restored_with_all_standard_mappings(): void
    {
        // Simulate an incomplete import without weakening the permanent catalog guards.
        $expected = DB::table('tooth_number_mappings')->join('teeth', 'teeth.id', '=', 'tooth_id')
            ->where('tooth_code', '51')->pluck('display_code', 'numbering_system_code')->all();
        $this->assertCount(3, $expected);
        foreach (['teeth', 'tooth_numbering_systems', 'tooth_number_mappings'] as $table) {
            $sql = DB::table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql');
            DB::statement(str_replace('CREATE TABLE', 'CREATE TEMP TABLE', $sql));
        }
        DB::statement('INSERT INTO temp.tooth_numbering_systems SELECT * FROM main.tooth_numbering_systems');
        $this->post(self::TEETH.'/complete', ['tooth_code' => '51', 'name' => 'Restored'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('primary', DB::table('teeth')->where('tooth_code', '51')->value('dentition_type'));
        $this->assertEquals($expected, DB::table('tooth_number_mappings')->pluck('display_code', 'numbering_system_code')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'tooth.created']);
    }

    public function test_access_and_audit_failure(): void
    {
        $owner = auth()->user();
        $this->actingAs(User::factory()->create())->get(self::SURFACES)->assertForbidden();
        $this->postJson(self::SURFACES, [])->assertForbidden();
        $this->postJson(self::SYSTEMS.'/create', [])->assertForbidden();
        $this->postJson(self::TEETH.'/complete', [])->assertForbidden();
        $this->actingAs($owner);
        DB::statement("CREATE TRIGGER reject_dental_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT,'no audit'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(self::SURFACES, ['code' => 'M', 'name' => 'Mesial']);
            $this->fail('Unaudited surface accepted');
        } catch (QueryException $error) {
            $this->assertStringContainsString('no audit', $error->getMessage());
        }
        $this->assertDatabaseCount('tooth_surfaces', 0);
    }
}
