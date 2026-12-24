<?php

namespace Tests\Feature;

use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\AdministrativeAreas\AdministrativeAreaTranslation;
use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\AdministrativeAreas\AdministrativeAreaTranslationService;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Reference\AdministrativeAreaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AdministrativeAreaTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/platform/master-data/administrative-areas';

    private AdministrativeArea $area;

    private string $url;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertTrue(app()->environment('testing'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null, 'app.fallback_locale' => 'en']);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        foreach (['en', 'fa-AF', 'ps-AF', 'fa', 'de'] as $code) {
            DB::table('locales')->insert(['code' => $code, 'english_name' => $code, 'is_active' => $code !== 'de',
                'text_direction' => in_array($code, ['en', 'de'], true) ? 'LTR' : 'RTL']);
        }
        $this->area = AdministrativeArea::factory()->create(['canonical_name' => 'Canonical']);
        $this->url = self::BASE.'/'.$this->area->id.'/translations';
    }

    private function grant(string ...$actions): User
    {
        $user = User::factory()->create(['scope' => 'platform']);
        $role = DB::table('roles')->insertGetId(['code' => 'tr_'.$user->id, 'name' => 'Translator '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['role_id' => $role, 'user_id' => $user->id, 'assigned_at' => now()]);
        foreach ($actions as $action) {
            $code = 'platform.'.(str_starts_with($action, 'area.') ? 'administrative_areas.'.substr($action, 5) : 'administrative_area_translations.'.$action);
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $this->actingAs($user);

        return $user;
    }

    private function seedName(string $locale, string $value): AdministrativeAreaTranslation
    {
        return AdministrativeAreaTranslation::factory()->create(['area_id' => $this->area->id, 'locale_code' => $locale, 'display_name' => $value]);
    }

    public function test_grants_protect_payload_search_and_mutations_separately(): void
    {
        $this->seedName('en', 'Localized label');
        $this->seedName('ps-AF', 'Another language');
        $new = ['translations' => [['locale_code' => 'fa-AF', 'action' => 'create', 'display_name' => 'کابل']]];
        $this->grant('view', 'create', 'update');
        $this->get(self::BASE)->assertForbidden();
        $this->grant('area.view', 'area.update');
        $this->get(self::BASE.'?country=AF')->assertInertia(fn (Assert $p) => $p
            ->where('areas.data.0.display_name', 'Localized label')->missing('areas.data.0.translations')
            ->missing('areas.data.0.removed_translations')->has('translationLocales', 0)->where('translationAbilities.view', false));
        $this->get(self::BASE.'?country=AF&q=Another')->assertInertia(fn (Assert $p) => $p->has('areas.data', 0));
        $this->putJson($this->url, $new)->assertForbidden();
        $this->grant('area.view', 'view', 'create', 'update');
        $this->get(self::BASE.'?country=AF')->assertInertia(fn (Assert $p) => $p
            ->where('areas.data.0.translations.en', 'Localized label')->where('translationAbilities.create', false));
        $this->putJson($this->url, $new)->assertForbidden();
        $this->grant('area.view', 'area.update', 'view', 'update');
        $this->putJson($this->url, $new)->assertForbidden();
        $this->grant('area.view', 'area.update', 'view', 'create');
        $this->putJson($this->url, ['translations' => [['locale_code' => 'en', 'action' => 'remove', 'expected_name' => 'Localized label']]])->assertForbidden();
        $this->grant('area.view', 'area.update');
        $this->expectException(HttpException::class);
        app(AdministrativeAreaTranslationService::class)->sync($this->area, $new['translations']);
    }

    public function test_create_update_remove_restore_and_signed_history(): void
    {
        $creator = $this->grant('area.view', 'area.update', 'view', 'create');
        $create = ['locale_code' => 'fa-AF', 'action' => 'create', 'display_name' => ' کابل '];
        $this->put($this->url, ['translations' => [$create]])->assertRedirect()->assertSessionHasNoErrors();
        $this->putJson($this->url, ['translations' => [$create]])->assertUnprocessable();
        $editor = $this->grant('area.view', 'area.update', 'view', 'update');
        $update = ['locale_code' => 'fa-AF', 'action' => 'update', 'expected_name' => 'کابل', 'display_name' => 'ولایت کابل'];
        $this->put($this->url, ['translations' => [$update]])->assertSessionHasNoErrors()->assertRedirect();
        $this->putJson($this->url, ['translations' => [$update]])->assertUnprocessable()->assertJsonValidationErrors('translations.0.expected_name');
        $key = ['locale_code' => 'fa-AF', 'expected_name' => 'ولایت کابل'];
        $this->put($this->url, ['translations' => [$key + ['action' => 'remove']]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Canonical', $this->area->displayName('fa-AF'));
        $this->assertSame(0, AdministrativeAreaTranslation::query()->count());
        $this->get(self::BASE.'?country=AF')->assertInertia(fn (Assert $p) => $p->where('areas.data.0.removed_translations.fa-AF', 'ولایت کابل'));
        $this->actingAs($creator)->putJson($this->url, ['translations' => [$create]])->assertUnprocessable();
        $restore = ['translations' => [$key + ['action' => 'restore']]];
        $this->putJson($this->url, $restore)->assertForbidden();
        $this->actingAs($editor)->put($this->url, $restore)->assertRedirect()->assertSessionHasNoErrors();
        $this->putJson($this->url, $restore)->assertUnprocessable();
        $this->assertDatabaseCount('administrative_area_translations', 1);
        $this->assertSame('ولایت کابل', $this->area->displayName('fa-AF'));

        $trail = app(AuditTrail::class);
        foreach (['created' => [null, 'کابل'], 'updated' => ['کابل', 'ولایت کابل'],
            'removed' => ['ولایت کابل', null], 'restored' => [null, 'ولایت کابل']] as $event => $values) {
            $log = AuditLog::where('action', 'administrative_area_translation.'.$event)->sole();
            $this->assertSame($this->area->id.':fa-AF', $log->entity_id);
            $this->assertSame($event === 'created' ? $creator->id : $editor->id, (int) $log->actor_id);
            $this->assertTrue($trail->verify($log));
            $change = DB::table('audit_log_changes')->where('audit_log_id', $log->id)->sole();
            $this->assertSame($values, [$change->old_value, $change->new_value]);
            $this->assertTrue($trail->verifyChange(['audit_log_id' => $log->id, 'field' => 'display_name',
                'old_value' => $change->old_value, 'new_value' => $change->new_value, 'integrity_hash' => $change->integrity_hash]));
        }
    }

    public function test_fallback_precedence_and_disabled_or_removed_names(): void
    {
        DB::table('country_locales')->insert(['country_code' => 'AF', 'locale_code' => 'ps-AF', 'is_default' => true]);
        $this->assertSame('Canonical', $this->area->displayName('fa-AF'));
        $this->seedName('en', 'English');
        $this->assertSame('English', $this->area->displayName('fa-AF'));
        $this->seedName('ps-AF', 'پښتو');
        $this->assertSame('پښتو', $this->area->displayName('fa-AF'));
        $this->seedName('fa', 'فارسی');
        $this->assertSame('فارسی', $this->area->displayName('fa-AF'));
        $this->seedName('fa-AF', 'دری');
        $this->assertSame('دری', $this->area->load('translations')->displayName('fa-AF'));
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => false]);
        $this->assertSame('English', $this->area->refresh()->displayName('de'));
        DB::table('administrative_area_translations')->where('locale_code', 'en')->update(['deleted_at' => now()]);
        $this->assertSame('Canonical', $this->area->refresh()->displayName('de'));
    }

    public function test_changed_languages_are_atomic_and_omissions_are_untouched(): void
    {
        $this->grant('area.view', 'area.update', 'view', 'create', 'update');
        $this->seedName('en', 'Original');
        $first = ['action' => 'create', 'locale_code' => 'fa-AF', 'display_name' => " E\u{0301} "];
        foreach (['fa-AF', 'FA-af', 'de', 'xx'] as $code) {
            $this->putJson($this->url, ['translations' => [$first, ['locale_code' => $code] + $first]])->assertUnprocessable();
        }
        $this->putJson($this->url, ['translations' => [$first, ['action' => 'update', 'locale_code' => 'en',
            'display_name' => 'Other', 'expected_name' => 'Stale']]])->assertUnprocessable();
        $this->assertDatabaseCount('administrative_area_translations', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'administrative_area_translation.created']);
        $this->put($this->url, ['translations' => [$first]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('É', $this->area->displayName('fa-AF'));
        $this->assertSame('Original', $this->area->displayName('en'));
        foreach ([' ', "\u{200B}", "Name\u{202E}", str_repeat('ن', 181)] as $invalid) {
            $this->putJson($this->url, ['translations' => [['action' => 'update', 'locale_code' => 'en',
                'display_name' => $invalid, 'expected_name' => 'Original']]])->assertUnprocessable();
        }
        $this->assertDatabaseHas('administrative_area_translations', [
            'area_id' => $this->area->id, 'locale_code' => 'en', 'display_name' => 'Original', 'deleted_at' => null,
        ]);
    }

    public function test_rollback_of_audit_failure_and_rejection_of_archived_parent(): void
    {
        $this->grant('area.view', 'area.update', 'view', 'create');
        DB::unprepared("CREATE TRIGGER reject_translation_audit BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT,'test'); END");
        $payload = ['translations' => [['locale_code' => 'en', 'action' => 'create', 'display_name' => 'Label']]];
        $this->putJson($this->url, $payload)->assertServerError();
        $this->assertDatabaseCount('administrative_area_translations', 0);
        DB::table('administrative_areas')->where('id', $this->area->id)->update(['is_active' => false]);
        DB::table('administrative_areas')->where('id', $this->area->id)->update(['deleted_at' => now()]);
        $this->putJson($this->url, $payload)->assertNotFound();
    }

    public function test_schema_replay_immutable_keys_and_safe_values(): void
    {
        $name = $this->seedName('en', 'Keep');
        $this->assertSame('en', $name->locale->code);
        $this->assertSame($this->area->id, $name->area->id);
        $migration = require database_path('migrations/reference-data/2026_12_22_200000_protect_administrative_area_translations.php');
        $migration->down();
        $migration->up();
        $other = AdministrativeArea::factory()->create();
        foreach ([
            "UPDATE administrative_area_translations SET locale_code = 'fa'",
            "UPDATE administrative_area_translations SET area_id = $other->id",
            "UPDATE administrative_area_translations SET display_name = '  '",
            'UPDATE administrative_area_translations SET display_name = char(8238)',
            "UPDATE administrative_area_translations SET display_name = printf('%0181d', 1)",
            'DELETE FROM administrative_area_translations',
            'INSERT OR REPLACE INTO administrative_area_translations SELECT * FROM administrative_area_translations',
        ] as $statement) {
            try {
                DB::statement($statement);
                $this->fail('Invalid direct write accepted');
            } catch (QueryException $error) {
                $this->assertSame('23000', (string) $error->getCode());
            }
        }
        $this->assertSame('Keep', $this->area->displayName('en'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_seeding_twice_preserves_removed_names(): void
    {
        $this->seed(AdministrativeAreaSeeder::class);
        $this->assertDatabaseCount('administrative_area_translations', 68);
        DB::table('administrative_area_translations')->where('locale_code', 'en')->update(['deleted_at' => now()]);
        $this->seed(AdministrativeAreaSeeder::class);
        $this->assertDatabaseCount('administrative_area_translations', 68);
        $this->assertSame(34, AdministrativeAreaTranslation::query()->count());
    }
}
