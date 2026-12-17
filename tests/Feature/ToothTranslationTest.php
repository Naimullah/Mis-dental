<?php

namespace Tests\Feature;

use App\Models\Teeth\Tooth;
use App\Models\Users\User;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ToothTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/teeth';

    public function test_seeded_translations_are_complete_and_constrained(): void
    {
        $this->seed(LocaleSeeder::class);
        $this->assertDatabaseCount('tooth_translations', 104);
        $tooth = Tooth::where('tooth_code', '55')->sole();
        $this->assertDatabaseHas('tooth_translations', [
            'tooth_id' => $tooth->id, 'locale_code' => 'fa-AF', 'display_name' => 'دندان آسیای بزرگ دوم بالا راست',
        ]);

        foreach ([
            ['tooth_id' => $tooth->id, 'locale_code' => 'fa-AF', 'display_name' => 'Duplicate'],
            ['tooth_id' => $tooth->id, 'locale_code' => 'xx', 'display_name' => 'Unknown locale'],
            ['tooth_id' => 99999, 'locale_code' => 'en', 'display_name' => 'Unknown tooth'],
            ['tooth_id' => $tooth->id, 'locale_code' => 'en', 'display_name' => ' '],
            ['tooth_id' => $tooth->id, 'locale_code' => 'en', 'display_name' => str_repeat('x', 121)],
        ] as $row) {
            try {
                DB::transaction(fn () => DB::table('tooth_translations')->insert($row));
                $this->fail('Expected the database to reject the translation.');
            } catch (QueryException) {
                $this->assertDatabaseCount('tooth_translations', 104);
            }
        }
    }

    public function test_translation_lifecycle_is_protected_audited_and_falls_back(): void
    {
        $this->withoutVite();
        $this->seed(LocaleSeeder::class);
        $tooth = Tooth::where('tooth_code', '11')->sole();
        $path = self::URL.'/'.$tooth->id.'/translations/fa-AF';
        $this->put($path, ['display_name' => 'Name'])->assertRedirect(route('login'));

        $owner = User::factory()->create();
        $this->actingAs($owner)->put($path, ['display_name' => 'Name'])->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->withSession(['locale' => 'fa-AF'])->from(self::URL);

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canManageTranslations', true)
            ->where('teeth.data.0.localized_name', 'دندان پیشین مرکزی بالا راست'));
        $this->put($path, ['display_name' => "Bad\u{202E}name"])->assertSessionHasErrors('display_name');
        $this->delete($path)->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('teeth.data.0.localized_name', null)
            ->where('teeth.data.0.tooth_name', 'Upper right central incisor'));

        $this->put($path, ['display_name' => 'نام دندان'])->assertSessionHasNoErrors();
        $this->put($path, ['display_name' => ' نام تازه '])->assertSessionHasNoErrors();
        $this->put($path, ['display_name' => 'نام تازه'])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('teeth.data.0.localized_name', 'نام تازه'));
        foreach (['created', 'updated', 'removed'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')->where([
                'action' => 'tooth.translation_'.$action,
                'entity_id' => $tooth->id.':fa-AF',
                'actor_id' => $owner->id,
            ])->count());
        }
    }
}
