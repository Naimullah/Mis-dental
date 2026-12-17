<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ToothNumberingSystemTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/tooth-numbering-systems';

    public function test_seeded_rows_and_constraints(): void
    {
        $this->seed(LocaleSeeder::class);
        $table = 'tooth_numbering_system_translations';
        $this->assertDatabaseCount($table, 6);
        foreach ([
            ['fdi', 'fa-AF', 'Duplicate'],
            ['missing', 'fa-AF', 'Missing system'],
            ['fdi', 'xx', 'Missing locale'],
            ['fdi', 'en', ' '],
            ['fdi', 'en', str_repeat('x', 121)],
        ] as [$system, $locale, $name]) {
            try {
                DB::transaction(fn () => DB::table($table)->insert([
                    'numbering_system_code' => $system, 'locale_code' => $locale, 'display_name' => $name,
                ]));
                $this->fail('Expected the database to reject the translation.');
            } catch (QueryException) {
                $this->assertDatabaseCount($table, 6);
            }
        }
    }

    public function test_localized_names_on_both_screens_and_audited_edits(): void
    {
        $this->withoutVite();
        $this->seed(LocaleSeeder::class);
        $path = self::URL.'/fdi/translations/fa-AF';
        $owner = User::factory()->create();
        $this->actingAs($owner)->put($path, ['display_name' => 'Name'])->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->withSession(['locale' => 'fa-AF'])->from(self::URL);

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canTranslate', true)
            ->where('systems.0.localized_name', 'اف‌دی‌آی (ISO 3950)'));
        $this->put($path, ['display_name' => "Bad\u{202E}name"])->assertSessionHasErrors('display_name');
        $this->delete($path)->assertSessionHasNoErrors();
        $this->get('/platform/master-data/teeth')->assertInertia(fn (Assert $page) => $page
            ->where('numberingSystems.0.localized_name', null)
            ->where('numberingSystems.0.name', 'FDI (ISO 3950)'));
        $this->put($path, ['display_name' => 'نام تازه'])->assertSessionHasNoErrors();
        $this->put($path, ['display_name' => 'نام جدید'])->assertSessionHasNoErrors();
        $this->put($path, ['display_name' => 'نام جدید'])->assertSessionHasNoErrors();
        $this->get('/platform/master-data/teeth')->assertInertia(fn (Assert $page) => $page
            ->where('numberingSystems.0.localized_name', 'نام جدید')
            ->where('numberingSystems.0.name', 'FDI (ISO 3950)')
            ->where('teeth.data.0.tooth_code', '11'));

        foreach (['created', 'updated', 'removed'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')->where([
                'action' => 'tooth_numbering_system.translation_'.$action,
                'entity_id' => 'fdi:fa-AF',
                'actor_id' => $owner->id,
            ])->count());
        }
    }

    public function test_translation_and_canonical_management_permissions_are_independent(): void
    {
        $this->seed(LocaleSeeder::class);
        app(PermissionCatalog::class)->sync(apply: true);
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'clinic_id' => null,
            'code' => 'numbering_translator',
            'name' => 'Numbering translator',
            'scope' => 'platform',
            'is_system' => false,
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);
        $grant = static function (string $permission) use ($role): void {
            DB::table('role_permissions')->insert([
                'role_id' => $role,
                'permission_id' => Permission::where('code', $permission)->sole()->id,
            ]);
        };
        $grant(Permission::VIEW_TOOTH_NUMBERING);
        $path = self::URL.'/fdi/translations/en';
        $this->actingAs($user)->put($path, ['display_name' => 'FDI'])->assertForbidden();
        $grant(Permission::MANAGE_TOOTH_NUMBERING_TRANSLATIONS);
        $this->put($path, ['display_name' => 'FDI'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('tooth_numbering_system_translations', [
            'numbering_system_code' => 'fdi', 'locale_code' => 'en', 'display_name' => 'FDI',
        ]);
        $this->put(self::URL.'/fdi', ['name' => 'Canonical rename'])->assertForbidden();
    }
}
