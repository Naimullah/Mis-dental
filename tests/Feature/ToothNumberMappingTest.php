<?php

namespace Tests\Feature;

use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberMapping;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** S03.04 tooth number mappings: read-only data, complete per system, read-only page. */
class ToothNumberMappingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/tooth-number-mappings';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_every_system_maps_every_tooth_with_unique_display_codes(): void
    {
        $teeth = Tooth::count();
        $this->assertSame(52, $teeth);

        foreach (['fdi', 'universal', 'palmer'] as $system) {
            $rows = ToothNumberMapping::where('numbering_system_code', $system);
            $this->assertSame($teeth, $rows->count(), "$system covers every tooth");
            $this->assertSame($teeth, $rows->distinct()->count('display_code'), "$system codes are unique");
        }
    }

    public function test_fdi_mapping_equals_the_tooth_code(): void
    {
        $mismatch = ToothNumberMapping::query()
            ->join('teeth', 'teeth.id', '=', 'tooth_number_mappings.tooth_id')
            ->where('numbering_system_code', 'fdi')
            ->whereColumn('display_code', '!=', 'teeth.tooth_code')
            ->count();

        $this->assertSame(0, $mismatch);
    }

    public function test_rows_cannot_be_updated_or_deleted_by_the_database(): void
    {
        $row = ToothNumberMapping::query()->firstOrFail();

        foreach ([
            fn () => DB::table('tooth_number_mappings')->where('tooth_id', $row->tooth_id)
                ->where('numbering_system_code', $row->numbering_system_code)->update(['display_code' => 'ZZ9']),
            fn () => DB::table('tooth_number_mappings')->where('tooth_id', $row->tooth_id)
                ->where('numbering_system_code', $row->numbering_system_code)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database accepted a change to a mapping.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('read-only', $exception->getMessage());
            }
        }

        $this->assertSame($row->display_code, ToothNumberMapping::query()
            ->where('tooth_id', $row->tooth_id)
            ->where('numbering_system_code', $row->numbering_system_code)->value('display_code'));
    }

    public function test_the_model_refuses_to_save_or_delete(): void
    {
        $row = ToothNumberMapping::query()->firstOrFail();

        $row->display_code = 'ZZ9';
        $this->expectException(LogicException::class);
        $row->save();
    }

    public function test_the_model_refuses_delete(): void
    {
        $this->expectException(LogicException::class);
        ToothNumberMapping::query()->firstOrFail()->delete();
    }

    public function test_page_lists_teeth_with_a_code_per_complete_system(): void
    {
        $this->actingAs($this->owner)->get(self::URL.'?per_page=10')->assertInertia(fn (Assert $page) => $page
            ->component('platform/master-data/tooth-number-mappings/index')
            ->where('mappings.total', 52)
            ->has('mappings.data', 10)
            ->where('systems.0.code', 'fdi')
            ->has('systems', 3)
            ->has('mappings.data.0.codes.fdi')
            ->has('mappings.data.0.codes.universal')
            ->has('mappings.data.0.codes.palmer'));
    }

    public function test_search_matches_any_systems_display_code_and_filters_work(): void
    {
        $palmer = ToothNumberMapping::where('numbering_system_code', 'palmer')->firstOrFail()->display_code;

        $this->actingAs($this->owner)->get(self::URL.'?q='.urlencode($palmer))
            ->assertInertia(fn (Assert $page) => $page->where('mappings.total', fn ($total) => $total >= 1));

        $this->actingAs($this->owner)->get(self::URL.'?q=%25')
            ->assertInertia(fn (Assert $page) => $page->where('mappings.total', 0));

        $this->actingAs($this->owner)->get(self::URL.'?dentition=primary')
            ->assertInertia(fn (Assert $page) => $page->where('mappings.total', Tooth::where('dentition_type', 'primary')->count()));

        $this->actingAs($this->owner)->get(self::URL.'?sort=tooth_code&direction=desc&per_page=10')
            ->assertInertia(fn (Assert $page) => $page->where('mappings.data.0.tooth_code', Tooth::max('tooth_code')));
    }

    public function test_bad_parameters_are_rejected_and_writes_do_not_exist(): void
    {
        $this->actingAs($this->owner)->get(self::URL.'?sort=id')->assertSessionHasErrors('sort');
        $this->actingAs($this->owner)->get(self::URL.'?per_page=1000')->assertSessionHasErrors('per_page');

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->actingAs($this->owner)->$method(self::URL)->assertStatus(405);
        }
    }

    public function test_access_requires_sign_in_and_the_teeth_permission(): void
    {
        $this->get(self::URL)->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();
    }
}
