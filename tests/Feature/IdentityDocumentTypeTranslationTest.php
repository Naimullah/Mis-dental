<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\IdentityDocumentTypes\IdentityDocumentTypeTranslation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IdentityDocumentTypeTranslationTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_document_translations_use_the_document_key_and_fall_back_by_locale(): void
    {
        $this->withoutVite();
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $id = DB::table('identity_document_types')->insertGetId([
            'country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Passport', 'is_active' => true,
        ]);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'fa', 'english_name' => 'Persian', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);

        $base = '/platform/master-data/identity-document-types';
        $url = "$base/$id/translations";
        $list = "$base?country=AF";
        $this->put($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());
        config(['master_data.open_access' => false]);
        $this->put($url)->assertForbidden();
        config(['master_data.open_access' => true]);
        // Translation writes need the owner or a role grant; the open switch is not enough.
        config(['role-permissions.owner_user_id' => auth()->id()]);

        $this->putJson($url, ['translations' => [['locale_code' => 'fa-AF', 'action' => 'create', 'display_name' => str_repeat('a', 161)]]])
            ->assertUnprocessable()->assertJsonValidationErrors('translations.0.display_name');
        $this->putJson($url, ['translations' => [['locale_code' => 'ps-AF', 'action' => 'create', 'display_name' => 'Disabled']]])
            ->assertUnprocessable()->assertJsonValidationErrors('translations.0.locale_code');

        $name = str_repeat('a', 160);
        $this->from($list)->put($url, ['translations' => [
            ['locale_code' => 'fa-AF', 'action' => 'create', 'display_name' => $name, 'help_text' => "First\r\nSecond"],
            ['locale_code' => 'fa', 'action' => 'create', 'display_name' => 'Base'],
        ]])->assertRedirect($list);
        $table = 'identity_document_type_translations';
        $identity = ['document_type_id' => $id, 'locale_code' => 'fa-AF'];
        $this->assertDatabaseHas($table, $identity + ['display_name' => $name, 'help_text' => "First\nSecond"]);
        $this->assertDatabaseCount('license_type_translations', 0);

        $localized = "translationData.localized.$id";
        $this->withSession(['locale' => 'fa-AF'])->get($list)->assertInertia(fn (Assert $page) => $page
            ->where('direction', 'rtl')->where($localized, ['display_name' => $name, 'help_text' => "First\nSecond"]));
        $this->put($url, ['translations' => [['locale_code' => 'fa-AF', 'action' => 'update', 'expected_name' => $name, 'expected_help' => "First\nSecond", 'display_name' => 'Updated']]])->assertRedirect();
        $this->assertDatabaseHas($table, $identity + ['display_name' => 'Updated', 'help_text' => null]);
        $this->put($url, ['translations' => [['locale_code' => 'fa-AF', 'action' => 'remove', 'expected_name' => 'Updated']]])->assertRedirect();
        $this->get($list)->assertInertia(fn (Assert $page) => $page->where($localized, ['display_name' => 'Base', 'help_text' => null]));

        DB::table('locales')->where('code', 'fa')->update(['is_active' => false]);
        $this->get($list)->assertInertia(fn (Assert $page) => $page->missing($localized)->where('documentTypes.data.0.name', 'Passport'));

        $row = ['document_type_id' => $id, 'locale_code' => 'fa', 'display_name' => 'Duplicate'];
        foreach ([
            [$row, 'Cannot replace a document type translation'],
            [array_replace($row, ['document_type_id' => $id + 1]), 'FOREIGN KEY constraint failed'],
            [array_replace($row, ['locale_code' => 'fr']), 'FOREIGN KEY constraint failed'],
        ] as [$invalid, $message]) {
            try {
                DB::table($table)->insert($invalid);
                $this->fail('The database accepted an invalid translation.');
            } catch (QueryException $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    private const TABLE = 'identity_document_type_translations';

    private const BASE = '/platform/master-data/identity-document-types';

    private function prepareEditor(): User
    {
        $this->withoutVite();
        $user = User::factory()->create();
        config(['role-permissions.owner_user_id' => $user->id, 'app.fallback_locale' => 'en']);
        $this->actingAs($user);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        foreach (['en', 'fa-AF', 'ps-AF'] as $code) {
            DB::table('locales')->insert(['code' => $code, 'english_name' => $code,
                'text_direction' => $code === 'en' ? 'LTR' : 'RTL', 'is_active' => true]);
        }

        return $user;
    }

    public function test_parent_form_saves_atomically_with_signed_changes_and_checked_restoration(): void
    {
        $actor = $this->prepareEditor();
        $create = ['action' => 'create', 'locale_code' => 'en', 'display_name' => 'Passport', 'help_text' => 'Book'];
        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Travel ID',
            'translations' => [$create]])->assertSessionHasNoErrors()->assertRedirect();
        $id = DB::table('identity_document_types')->sole()->id;
        $url = self::BASE."/$id";
        $update = ['action' => 'update', 'locale_code' => 'en', 'expected_name' => 'Passport', 'expected_help' => 'Book',
            'display_name' => 'Travel passport', 'help_text' => 'New help'];
        $this->put($url, ['name' => 'Travel ID', 'translations' => [$update]])->assertSessionHasNoErrors()->assertRedirect();
        $this->putJson($url, ['name' => 'Conflict', 'translations' => [$update]])->assertUnprocessable();
        $this->assertDatabaseHas('identity_document_types', ['id' => $id, 'name' => 'Travel ID']);
        $url .= '/translations';
        $remove = ['action' => 'remove', 'locale_code' => 'en', 'expected_name' => 'Travel passport', 'expected_help' => 'New help'];
        $restore = ['action' => 'restore'] + $remove;
        $this->putJson($url, ['translations' => [$restore]])->assertUnprocessable();
        $this->putJson($url, ['translations' => [['expected_help' => 'stale'] + $remove]])->assertUnprocessable();
        $this->put($url, ['translations' => [$remove]])->assertSessionHasNoErrors();
        $this->assertSame(0, IdentityDocumentTypeTranslation::count());
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->putJson($url, ['translations' => [$create]])->assertUnprocessable();
        $this->putJson($url, ['translations' => [['expected_name' => 'stale'] + $restore]])->assertUnprocessable();
        DB::table('locales')->where('code', 'en')->update(['is_active' => false]);
        $this->putJson($url, ['translations' => [$restore]])->assertUnprocessable();
        DB::table('locales')->where('code', 'en')->update(['is_active' => true]);
        $this->put($url, ['translations' => [$restore]])->assertSessionHasNoErrors();
        $this->assertSame('New help', IdentityDocumentTypeTranslation::query()->sole()->help_text);

        $logs = AuditLog::where('entity_type', 'identity_document_type_translation')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'removed', 'restored'], $logs->map(fn ($log) => str($log->action)->afterLast('.')->toString())->all());
        foreach ($logs as $log) {
            $this->assertSame("$id:en", $log->entity_id);
            $this->assertSame($actor->id, (int) $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame(2, DB::table('audit_log_changes')->where('audit_log_id', $log->id)->count());
        }
    }

    public function test_duplicate_and_invalid_languages_reject_the_batch_and_default_fallback_is_deterministic(): void
    {
        $this->prepareEditor();
        $type = IdentityDocumentType::factory()->forCountry('AF')->create();
        $id = $type->id;
        $url = self::BASE."/$id/translations";
        $en = ['action' => 'create', 'locale_code' => 'en', 'display_name' => 'English'];
        $ps = ['action' => 'create', 'locale_code' => 'ps-AF', 'display_name' => 'Pashto', 'help_text' => 'Help'];
        $this->putJson($url, ['translations' => [$en, $en]])->assertUnprocessable()
            ->assertJsonValidationErrors(['translations.0.locale_code', 'translations.1.locale_code']);
        foreach ([['locale_code' => 'EN'], ['locale_code' => 'xx'], ['display_name' => ' '],
            ['help_text' => str_repeat('x', 4001)], ['help_text' => "bad\u{202E}"], ['document_type_id' => 99]] as $invalid) {
            $this->putJson($url, ['translations' => [$en, $invalid + $ps]])->assertUnprocessable();
            $this->assertDatabaseCount(self::TABLE, 0);
        }
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'identity_document_type_translation']);
        $this->put($url, ['translations' => [$en, $ps]])->assertSessionHasNoErrors();
        $this->putJson($url, ['translations' => [$en]])->assertUnprocessable()->assertJsonValidationErrors('translations.0.locale_code');
        $list = self::BASE.'?country=AF';
        $path = "translationData.localized.$id";
        $this->withSession(['locale' => 'fa-AF'])->get($list)->assertInertia(fn (Assert $page) => $page->where("$path.display_name", 'English'));
        DB::table('country_locales')->insert(['country_code' => 'AF', 'locale_code' => 'ps-AF', 'is_default' => true]);
        $this->get($list)->assertInertia(fn (Assert $page) => $page->where($path, ['display_name' => 'Pashto', 'help_text' => 'Help']));
        $this->put($url, ['translations' => [['action' => 'remove', 'locale_code' => 'ps-AF',
            'expected_name' => 'Pashto', 'expected_help' => 'Help']]])->assertSessionHasNoErrors();
        $this->get($list)->assertInertia(fn (Assert $page) => $page->where("$path.display_name", 'English')->where("$path.help_text", null));
    }

    public function test_factory_relations_database_guards_and_replay_preserve_rows(): void
    {
        $this->prepareEditor();
        $type = IdentityDocumentType::factory()->forCountry('AF')->create();
        $key = ['document_type_id' => $type->id, 'locale_code' => 'en'];
        $row = IdentityDocumentTypeTranslation::factory()->create($key + ['display_name' => 'Original', 'help_text' => 'Note']);
        $this->assertTrue($row->documentType->is($type));
        $this->assertSame('en', $row->locale->code);
        $migration = require database_path('migrations/reference-data/2026_12_22_233000_protect_identity_document_type_translations.php');
        $migration->down();
        $migration->up();
        $query = DB::table(self::TABLE);
        foreach ([
            fn () => $query->update(['locale_code' => 'fa-AF']),
            fn () => $query->update(['help_text' => str_repeat('x', 4001)]),
            fn () => $query->update(['deleted_at' => now(), 'help_text' => 'Changed']),
            fn () => $query->delete(),
            fn () => DB::statement('INSERT OR REPLACE INTO identity_document_type_translations (document_type_id,locale_code,display_name) VALUES (?, ?, ?)', [$type->id, 'en', 'Replace']),
        ] as $invalid) {
            try {
                DB::transaction($invalid);
                $this->fail('Invalid direct write succeeded.');
            } catch (QueryException) {
                $this->assertDatabaseHas(self::TABLE, $key + ['display_name' => 'Original', 'help_text' => 'Note', 'deleted_at' => null]);
            }
        }
    }
}
