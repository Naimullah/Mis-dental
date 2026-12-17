<?php

namespace Tests\Feature;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionTranslations;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PermissionTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/permissions';

    private int $id;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $connection = DB::connection();
        $this->assertSame('sqlite', $connection->getConfig('driver'));
        $this->assertSame(':memory:', $connection->getConfig('database'));
        $this->assertEmpty($connection->getConfig('read'));
        $this->assertEmpty($connection->getConfig('write'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->id = DB::table('permissions')->insertGetId([
            'code' => 'platform.example.view', 'description' => 'Canonical description', 'sensitivity' => 'medium',
        ]);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'fa', 'english_name' => 'Persian', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
    }

    public function test_translations_require_maintainer_access_and_active_locale_to_save(): void
    {
        $url = self::URL.'/'.$this->id.'/translations/';
        $this->put($url.'fa')->assertRedirect(route('login'));
        $viewer = User::factory()->create();
        config(['permissions.viewer_ids' => [(string) $viewer->id]]);
        $this->actingAs($viewer);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canMaintainTranslations', false));
        $this->put($url.'fa', ['display_name' => 'Denied'])->assertForbidden();
        $this->delete($url.'fa')->assertForbidden();
        $this->assertSame(2, DB::table('audit_logs')->where([
            'action' => 'permission.translation_refused', 'actor_id' => $viewer->id, 'entity_id' => $this->id.':fa',
        ])->count());

        $this->maintainer();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canMaintainTranslations', true));
        $this->putJson($url.'ps-AF', ['display_name' => 'Disabled'])->assertUnprocessable()->assertJsonValidationErrors('locale_code');
        $this->putJson($url.'fr', ['display_name' => 'Unknown'])->assertNotFound();
        $this->putJson($url.'fa', ['display_name' => str_repeat('د', 121)])->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->putJson($url.'fa', ['display_name' => '  '])->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->putJson($url.'fa', ['display_name' => 'Valid', 'description' => "Bad\u{202E}"])->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->assertDatabaseCount('permission_translations', 0);
    }

    public function test_translation_identity_and_signed_change_evidence(): void
    {
        $this->maintainer();
        $url = self::URL.'/'.$this->id.'/translations/fa-AF';
        $identity = ['permission_id' => $this->id, 'locale_code' => 'fa-AF'];
        $this->putJson($url, ['display_name' => 'Denied', 'permission_id' => $this->id + 1, 'sensitivity' => 'critical'])
            ->assertUnprocessable()->assertJsonValidationErrors(['permission_id', 'sensitivity']);
        $this->put($url, ['display_name' => str_repeat('د', 120)])->assertRedirect();
        $this->put($url, ['display_name' => 'Updated', 'description' => 'Optional'])->assertRedirect();
        $this->put($url, ['display_name' => 'Updated', 'description' => 'Optional'])->assertRedirect();
        $this->assertDatabaseCount('permission_translations', 1);
        $this->assertDatabaseHas('permission_translations', $identity + ['display_name' => 'Updated']);
        $updates = \App\Models\Audit\AuditLog::query()->where('entity_id', $this->id.':fa-AF')->orderBy('id')->get();
        $this->assertSame(['permission.translation_refused', 'permission.translation_saved', 'permission.translation_saved'], $updates->pluck('action')->all());
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $updates->first()->id, 'field' => 'reason', 'new_value' => 'protected_parent']);
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $updates->last()->id, 'field' => 'display_name', 'old_value' => str_repeat('د', 120), 'new_value' => 'Updated']);
        foreach ($updates as $event) {
            $this->assertTrue(app(\App\Services\Audit\AuditTrail::class)->verify($event));
        }
        $this->assertDatabaseHas('permissions', ['id' => $this->id, 'code' => 'platform.example.view', 'sensitivity' => 'medium']);
    }

    public function test_search_filter_fallback_update_and_inactive_removal(): void
    {
        $this->maintainer();
        $url = self::URL.'/'.$this->id.'/translations/';
        $localized = 'localized.'.$this->id;
        $this->from(self::URL)->put($url.'fa', ['display_name' => 'Base name'])->assertRedirect(self::URL);
        $this->from(self::URL)->put($url.'fa-AF', ['display_name' => '  نمایش  ', 'description' => "First\r\nSecond"])->assertRedirect(self::URL);

        $this->withSession(['locale' => 'fa-AF'])->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where($localized, ['display_name' => 'نمایش', 'description' => "First\nSecond"]));
        $this->get(self::URL.'?q='.rawurlencode('نمایش').'&locale=fa-AF')->assertInertia(fn (Assert $page) => $page->where('permissions.total', 1));
        $this->get(self::URL.'?q='.rawurlencode('نمایش').'&locale=fa')->assertInertia(fn (Assert $page) => $page->where('permissions.total', 0));

        $this->put($url.'fa-AF', ['display_name' => 'Updated'])->assertRedirect();
        $this->assertDatabaseCount('permission_translations', 2);
        $this->delete($url.'fa-AF')->assertRedirect();
        $removed = \App\Models\Audit\AuditLog::query()->where([
            'action' => 'permission.translation_removed', 'entity_id' => $this->id.':fa-AF',
        ])->sole();
        $this->assertTrue(app(\App\Services\Audit\AuditTrail::class)->verify($removed));
        $this->assertDatabaseHas('audit_log_changes', [
            'audit_log_id' => $removed->id, 'field' => 'display_name', 'old_value' => 'Updated', 'new_value' => null,
        ]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where($localized, ['display_name' => 'Base name', 'description' => 'Canonical description']));

        DB::table('locales')->where('code', 'fa')->update(['is_active' => false]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where($localized, ['display_name' => 'platform.example.view', 'description' => 'Canonical description'])
            ->has('permissions.data.0.translations', 1));
        $this->get(self::URL.'?q=Base+name')->assertInertia(fn (Assert $page) => $page->where('permissions.total', 0));
        $this->delete($url.'fa')->assertRedirect();
        $this->assertDatabaseMissing('permission_translations', ['deleted_at' => null]);
        $this->assertDatabaseHas('permissions', ['id' => $this->id, 'code' => 'platform.example.view', 'description' => 'Canonical description']);
    }

    public function test_database_enforces_composite_uniqueness_and_foreign_keys(): void
    {
        $row = ['permission_id' => $this->id, 'locale_code' => 'fa', 'display_name' => 'Base'];
        DB::table('permission_translations')->insert($row);

        foreach ([
            [$row, 'UNIQUE constraint failed'],
            [array_replace($row, ['permission_id' => $this->id + 1]), 'FOREIGN KEY constraint failed'],
            [array_replace($row, ['locale_code' => 'fr']), 'FOREIGN KEY constraint failed'],
        ] as [$invalid, $message]) {
            try {
                DB::table('permission_translations')->insert($invalid);
                $this->fail('The database accepted an invalid translation.');
            } catch (QueryException $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    public function test_fallback_uses_configured_language_and_additional_locales_are_supported(): void
    {
        $this->maintainer();
        $url = self::URL.'/'.$this->id.'/translations/';
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR'],
            ['code' => 'es-MX', 'english_name' => 'Spanish (Mexico)', 'text_direction' => 'LTR'],
        ]);
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => true]);
        $this->put($url.'en', ['display_name' => 'English name', 'description' => 'English description'])->assertSessionHasNoErrors();
        $key = 'localized.'.$this->id;
        $this->withSession(['locale' => 'fa-AF'])->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where($key, ['display_name' => 'English name', 'description' => 'English description']));
        foreach (['ps-AF' => 'Pashto name', 'es-MX' => 'Spanish name'] as $code => $name) {
            $this->put($url.$code, ['display_name' => $name])->assertSessionHasNoErrors();
            $this->get(self::URL.'?locale='.$code)->assertInertia(fn (Assert $page) => $page
                ->where('permissions.total', 1)
                ->where($key, ['display_name' => $name, 'description' => 'English description']));
            $translation = Locale::query()->findOrFail($code)->permissionTranslations()->sole();
            $this->assertSame($this->id, $translation->permission->id);
            $this->assertSame($code, $translation->locale->code);
        }
    }

    public function test_service_refuses_unauthorized_and_deactivated_maintainers(): void
    {
        $clinic = User::factory()->create(['scope' => 'clinic']);
        $maintainer = User::factory()->create();
        config(['permissions.translation_maintainer_ids' => [(string) $clinic->id, (string) $maintainer->id]]);
        $permission = Permission::query()->findOrFail($this->id);
        $locale = Locale::query()->findOrFail('fa');
        $service = app(PermissionTranslations::class);
        $service->save($permission, $locale, ['display_name' => 'Original'], $maintainer);
        User::query()->whereKey($maintainer->id)->update(['is_active' => false]);

        foreach ([
            fn () => $service->save($permission, $locale, ['display_name' => 'Denied'], $clinic),
            fn () => $service->remove($permission, $locale, $maintainer),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An unauthorized translation change succeeded.');
            } catch (AuthorizationException) {
                $this->assertDatabaseHas('permission_translations', ['permission_id' => $this->id, 'display_name' => 'Original']);
            }
        }
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'permission.translation_saved')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'permission.translation_refused')->count());
    }

    private function maintainer(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        config(['permissions.translation_maintainer_ids' => [(string) $user->id]]);
    }
}
