<?php

namespace Tests\Feature;

use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ToothNumberingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/teeth';

    public function test_universal_labels_match_the_ada_mapping_in_fdi_order(): void
    {
        $actual = DB::table('tooth_number_mappings')->join('teeth', 'teeth.id', '=', 'tooth_id')
            ->where('numbering_system_code', 'universal')
            ->orderBy('tooth_code')->pluck('display_code')
            ->all();

        $this->assertSame(explode(' ', '8 7 6 5 4 3 2 1 9 10 11 12 13 14 15 16 24 23 22 21 20 19 18 17 25 26 27 28 29 30 31 32 E D C B A F G H I J O N M L K P Q R S T'), $actual);
        $this->assertCount(52, array_unique($actual));
    }

    public function test_database_enforces_numbering_system_constraints(): void
    {
        $this->assertSame(['fdi', 'palmer', 'universal'], ToothNumberingSystem::orderBy('code')->pluck('code')->all());

        foreach ([
            fn () => DB::table('tooth_numbering_systems')->where('code', 'fdi')->update(['is_active' => false]),
            fn () => DB::table('tooth_numbering_systems')->where('code', 'universal')->update(['code' => 'renamed']),
            fn () => DB::table('tooth_numbering_systems')->insert(['code' => 'Invalid', 'name' => 'Invalid code', 'is_active' => true]),
            fn () => DB::table('tooth_numbering_systems')->insert(['code' => 'empty', 'name' => ' ', 'is_active' => true]),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertTrue(ToothNumberingSystem::findOrFail('fdi')->is_active);
            }
        }
    }

    public function test_mapping_constraints_preserve_tooth_identity(): void
    {
        $this->assertDatabaseCount('tooth_number_mappings', 156);
        $tooth = Tooth::where('tooth_code', '11')->sole();
        $rows = DB::table('tooth_number_mappings')->where('tooth_id', $tooth->id);
        $this->assertSame(['fdi' => '11', 'palmer' => '1┘', 'universal' => '8'], $rows->orderBy('numbering_system_code')
            ->pluck('display_code', 'numbering_system_code')->all());

        foreach ([
            fn () => (clone $rows)->where('numbering_system_code', 'palmer')->update(['display_code' => '2┘']),
            fn () => (clone $rows)->where('numbering_system_code', 'palmer')->update(['display_code' => ' ']),
            fn () => (clone $rows)->where('numbering_system_code', 'palmer')->update(['display_code' => str_repeat('X', 17)]),
            fn () => DB::table('tooth_number_mappings')->insert(['tooth_id' => $tooth->id, 'numbering_system_code' => 'palmer', 'display_code' => 'Z']),
            fn () => DB::table('tooth_number_mappings')->insert(['tooth_id' => 99999, 'numbering_system_code' => 'palmer', 'display_code' => 'Z']),
            fn () => DB::table('tooth_number_mappings')->insert(['tooth_id' => $tooth->id, 'numbering_system_code' => 'unknown', 'display_code' => 'Z']),
            fn () => DB::table('teeth')->where('id', $tooth->id)->delete(),
            fn () => DB::table('tooth_numbering_systems')->where('code', 'palmer')->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('tooth_number_mappings', 156);
            }
        }
    }

    public function test_palmer_requires_full_coverage_to_activate_and_uses_stored_labels(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        $status = '/platform/master-data/tooth-numbering-systems/palmer/status';

        $this->get(self::URL.'?numbering=palmer')->assertInertia(fn (Assert $page) => $page
            ->where('filters.numbering', 'fdi')->has('numberingSystems', 2));

        // Mapping rows are read-only, so incomplete coverage is simulated with a new, partly mapped system.
        DB::table('tooth_numbering_systems')->insert(['code' => 'partial', 'name' => 'Partial', 'is_active' => false]);
        $partial = DB::table('tooth_number_mappings')->where('numbering_system_code', 'fdi')->orderBy('tooth_id')->get()
            ->map(fn ($row): array => ['tooth_id' => $row->tooth_id, 'numbering_system_code' => 'partial', 'display_code' => $row->display_code])
            ->all();
        $missing = array_pop($partial);
        DB::table('tooth_number_mappings')->insert($partial);
        $this->patch('/platform/master-data/tooth-numbering-systems/partial/status', ['is_active' => true])->assertSessionHasErrors('is_active');
        $this->assertFalse(ToothNumberingSystem::findOrFail('partial')->is_active);
        DB::table('tooth_number_mappings')->insert($missing);
        $this->patch('/platform/master-data/tooth-numbering-systems/partial/status', ['is_active' => true])->assertSessionHasNoErrors();
        $this->patch('/platform/master-data/tooth-numbering-systems/partial/status', ['is_active' => false])->assertSessionHasNoErrors();

        $this->patch($status, ['is_active' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'tooth_numbering_system.activated', 'entity_id' => 'palmer']);
        $this->get(self::URL.'?numbering=palmer&dentition=primary')->assertInertia(fn (Assert $page) => $page
            ->where('filters.numbering', 'palmer')->has('numberingSystems', 3)
            ->where('teeth.data.0.display_code', 'A┘')
            ->where('teeth.data.5.display_code', '└A')
            ->where('teeth.data.10.display_code', '┌A')
            ->where('teeth.data.15.display_code', 'A┐'));
    }

    public function test_numbering_is_a_per_view_preference_and_inactive_mappings_fall_back_to_fdi(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $this->actingAs($user)->get(self::URL.'?numbering=universal')->assertForbidden();
        config(['role-permissions.owner_user_id' => $user->id]);
        $canonical = Tooth::where('tooth_code', '11')->firstOrFail();

        $this->get(self::URL.'?numbering=universal&per_page=10')
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.numbering', 'universal')
                ->has('numberingSystems', 2)
                ->where('teeth.data.0.id', $canonical->id)
                ->where('teeth.data.0.tooth_code', '11')
                ->where('teeth.data.0.display_code', '8')
                ->where('teeth.next_page_url', fn ($url) => str_contains($url, 'numbering=universal')));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('filters.numbering', 'fdi')
            ->where('teeth.data.0.display_code', '11'));
        $this->getJson(self::URL.'?numbering=unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('numbering');

        DB::table('tooth_numbering_systems')->where('code', 'universal')->update(['is_active' => false]);
        DB::table('tooth_numbering_systems')->insert(['code' => 'unmapped', 'name' => 'Unmapped', 'is_active' => true]);
        $this->get(self::URL.'?numbering=universal')->assertInertia(fn (Assert $page) => $page
            ->where('filters.numbering', 'fdi')
            ->has('numberingSystems', 1)
            ->where('numberingSystems.0.code', 'fdi')
            ->where('teeth.data.0.display_code', '11'));
    }
}
