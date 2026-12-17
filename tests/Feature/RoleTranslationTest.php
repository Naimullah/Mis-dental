<?php

namespace Tests\Feature;

use App\Models\Localization\Locale;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RoleTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/roles';

    private Role $role;

    private User $maintainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(LocaleSeeder::class);
        app(RoleCatalog::class)->sync(apply: true);
        $this->role = Role::query()->where('code', 'platform_admin')->firstOrFail();
        $this->maintainer = User::factory()->create();
        config(['roles.maintainer_ids' => [(string) $this->maintainer->id]]);
    }

    public function test_maintainer_can_edit_and_remove_translations_without_changing_the_system_role(): void
    {
        $this->actingAs($this->maintainer);
        foreach (['en', 'fa-AF', 'ps-AF'] as $code) {
            $this->put($this->endpoint($code), ['display_name' => 'Localized '.$code])->assertSessionHasNoErrors();
        }
        $this->put($this->endpoint('fa-AF'), ['display_name' => '  Localized updated  ', 'description' => "Line one\r\nLine two"])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('role_translations', 3);
        $translation = Locale::query()->findOrFail('fa-AF')->roleTranslations()->firstOrFail();
        $this->assertSame('Localized updated', $translation->display_name);
        $this->assertSame("Line one\nLine two", $translation->description);
        $this->assertTrue($translation->role->is($this->role));
        $this->assertSame('Platform Administrator', $this->role->fresh()->name);

        $this->get(self::URL.'?locale=fa-AF&q=Localized')->assertInertia(fn (Assert $page) => $page
            ->where('translationLocale', 'fa-AF')
            ->where('roles.total', 1)
            ->where("roleTranslations.{$this->role->id}.display_name", 'Localized updated')
            ->has("roleTranslations.{$this->role->id}.translations", 3));

        Locale::query()->whereKey('fa-AF')->update(['is_active' => false]);
        $this->putJson($this->endpoint('fa-AF'), ['display_name' => 'Blocked'])->assertUnprocessable()->assertJsonValidationErrors('locale_code');
        $this->delete($this->endpoint('fa-AF'))->assertRedirect();
        $this->assertDatabaseMissing('role_translations', ['role_id' => $this->role->id, 'locale_code' => 'fa-AF', 'deleted_at' => null]);
    }

    public function test_fallback_uses_enabled_exact_base_and_configured_languages_and_supports_additional_locales(): void
    {
        $this->actingAs($this->maintainer);
        Locale::query()->insert([
            'code' => 'fa', 'english_name' => 'Persian', 'text_direction' => 'rtl', 'is_active' => true,
        ]);
        Locale::query()->insert([
            'code' => 'fr-CA', 'english_name' => 'Canadian French', 'text_direction' => 'ltr', 'is_active' => true,
        ]);
        $this->post('/locale', ['locale' => 'fa-AF']);
        $key = "roleTranslations.{$this->role->id}.display_name";
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where($key, 'Platform Administrator'));
        $this->put($this->endpoint('en'), ['display_name' => 'English name'])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where($key, 'English name'));
        $this->put($this->endpoint('fa'), ['display_name' => 'Base name'])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where($key, 'Base name'));
        $this->put($this->endpoint('fa-AF'), ['display_name' => 'Exact name'])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where($key, 'Exact name'));

        config(['role-permissions.owner_user_id' => $this->maintainer->id]);
        $user = User::factory()->create();
        $this->post('/platform/security/user-roles', ['user_id' => $user->id, 'role_id' => $this->role->id])
            ->assertSessionHasNoErrors();
        $this->get('/platform/security/user-roles')->assertInertia(fn (Assert $page) => $page
            ->where('roleOptions.0.name', 'Exact name')
            ->where('assignments.data.0.role_name', 'Exact name'));

        $this->put($this->endpoint('fr-CA'), ['display_name' => 'Canadian name'])->assertSessionHasNoErrors();
        $this->get(self::URL.'?locale=fr-CA')->assertInertia(fn (Assert $page) => $page
            ->where('roles.total', 1)->where($key, 'Canadian name'));
    }

    public function test_writes_require_an_active_platform_role_maintainer_and_valid_text_and_locale(): void
    {
        $other = User::factory()->create();
        $clinic = User::factory()->create(['scope' => 'clinic']);
        config(['roles.maintainer_ids' => [(string) $this->maintainer->id, (string) $clinic->id]]);
        foreach ([$other, $clinic] as $actor) {
            $this->actingAs($actor)->putJson($this->endpoint('en'), ['display_name' => 'Denied'])->assertForbidden();
            $this->deleteJson($this->endpoint('en'))->assertForbidden();
        }

        $this->actingAs($this->maintainer);
        $this->putJson($this->endpoint('unknown'), ['display_name' => 'Unknown'])->assertNotFound();
        $this->putJson($this->endpoint('en'), ['display_name' => str_repeat('a', 161)])
            ->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->putJson($this->endpoint('en'), ['display_name' => 'Valid', 'description' => str_repeat('a', 4001)])
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->putJson($this->endpoint('en'), ['display_name' => "Invalid\u{202E}"])
            ->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->ensureClinic(55);
        $clinicRole = DB::table('roles')->insertGetId([
            'clinic_id' => 55, 'code' => 'local_role', 'name' => 'Local role', 'scope' => 'clinic', 'is_system' => false,
        ]);
        $url = self::URL."/{$clinicRole}/translations/en";
        $this->putJson($url, ['display_name' => 'Denied'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->assertDatabaseCount('role_translations', 0);
    }

    public function test_schema_rejects_duplicate_role_and_locale_pairs(): void
    {
        $row = ['role_id' => $this->role->id, 'locale_code' => 'en', 'display_name' => 'A role'];
        DB::table('role_translations')->insert($row);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('role_translations')->insert($row);
    }

    private function endpoint(string $locale): string
    {
        return self::URL."/{$this->role->id}/translations/{$locale}";
    }
}
