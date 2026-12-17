<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Models\Services\ServiceTranslation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ServiceTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/services';

    private User $owner;

    private Service $service;

    private string $translation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        $this->service = Service::factory()->create(['name' => 'Cleaning']);
        $this->translation = self::URL."/{$this->service->id}/translations/fa-AF";
    }

    public function test_save_change_remove_list_search_and_signed_audit(): void
    {
        $this->actingAs($this->owner);
        $input = ['display_name' => ' پاک‌کاری ', 'description' => "سطر اول\r\nسطر دوم"];

        $this->put($this->translation, $input)->assertSessionHasNoErrors();
        $this->put($this->translation, $input)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('service_translations', ['display_name' => 'پاک‌کاری', 'description' => "سطر اول\nسطر دوم"]);

        $this->withSession(['locale' => 'fa-AF'])->get(self::URL.'?q='.urlencode('پاک'))->assertInertia(fn (Assert $page) => $page
            ->has('services.data', 1)->where('services.data.0.localized_name', 'پاک‌کاری')
            ->where('services.data.0.translations.0.locale_code', 'fa-AF')->has('translationLocales', 2));

        $this->put($this->translation, ['display_name' => 'پاک‌کاری', 'description' => '   '])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('service_translations', ['description' => null]);
        $this->delete($this->translation)->assertSessionHasNoErrors();
        $this->delete($this->translation)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('service_translations', ['deleted_at' => null]);

        $events = AuditLog::query()->where('entity_type', 'service_translation')->orderBy('id')->get();
        $this->assertSame(
            ['service.translation_created', 'service.translation_updated', 'service.translation_removed'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_input_and_language_rules(): void
    {
        $this->actingAs($this->owner);
        $valid = ['display_name' => 'Name', 'description' => null];

        $this->put($this->translation, [...$valid, 'display_name' => '  '])->assertSessionHasErrors('display_name');
        $this->put($this->translation, [...$valid, 'display_name' => str_repeat('x', 181)])->assertSessionHasErrors('display_name');
        $this->put($this->translation, [...$valid, 'description' => str_repeat('x', 4001)])->assertSessionHasErrors('description');
        $this->put($this->translation, [...$valid, 'description' => "hidden\u{202E}"])->assertSessionHasErrors('description');
        $this->put($this->translation, ['display_name' => 'Name'])->assertSessionHasErrors('description');
        $this->put($this->translation, [...$valid, 'service_id' => 999])->assertSessionHasErrors('service_id');
        $this->put(self::URL."/{$this->service->id}/translations/ps-AF", $valid)->assertSessionHasErrors('locale_code');
        $this->put(self::URL."/{$this->service->id}/translations/de", $valid)->assertNotFound();
        $this->put(self::URL.'/99999/translations/fa-AF', $valid)->assertNotFound();
        $this->assertDatabaseCount('service_translations', 0);
    }

    public function test_validation_messages_name_fields_in_the_interface_language(): void
    {
        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF'])
            ->put($this->translation, ['display_name' => '', 'description' => str_repeat('x', 4001)])
            ->assertSessionHasErrors(['display_name', 'description']);
        foreach (['display_name' => 'Display name', 'description' => 'Description'] as $field => $label) {
            $message = session('errors')->first($field);
            $this->assertStringContainsString(mb_strtolower(__($label, [], 'fa-AF')), $message);
            $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bmust\b/', $message);
        }
    }

    public function test_translating_is_its_own_permission(): void
    {
        ServiceTranslation::factory()->create(['service_id' => $this->service->id, 'locale_code' => 'fa-AF']);
        $input = ['display_name' => 'New', 'description' => null];

        $manager = User::factory()->create();
        $this->grant($manager, Permission::MANAGE_SERVICES);
        $this->actingAs($manager)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canManageTranslations', false)->has('translationLocales', 0)->missing('services.data.0.translations'));
        $this->put($this->translation, $input)->assertForbidden();
        $this->delete($this->translation)->assertForbidden();

        $translator = User::factory()->create();
        $this->grant($translator, Permission::VIEW_SERVICES);
        $this->grant($translator, Permission::MANAGE_SERVICE_TRANSLATIONS);
        $this->actingAs($translator)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canManage', false)->where('canManageTranslations', true));
        $this->put($this->translation, $input)->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$this->service->id}/status", ['is_active' => false])->assertForbidden();

        // The translation permission alone does not open the catalog.
        $only = User::factory()->create();
        $this->grant($only, Permission::MANAGE_SERVICE_TRANSLATIONS);
        $this->actingAs($only)->put($this->translation, $input)->assertForbidden();
    }

    public function test_database_guards_translations(): void
    {
        ServiceTranslation::factory()->create(['service_id' => $this->service->id, 'locale_code' => 'fa-AF']);
        $other = Service::factory()->create();
        $row = ['service_id' => $other->id, 'locale_code' => 'fa-AF', 'display_name' => 'Name'];
        $writes = [
            fn () => DB::table('service_translations')->insert([...$row, 'service_id' => $this->service->id]),
            fn () => DB::table('service_translations')->insert([...$row, 'service_id' => 99999]),
            fn () => DB::table('service_translations')->insert([...$row, 'locale_code' => 'de']),
            fn () => DB::table('service_translations')->insert([...$row, 'display_name' => ' ']),
            fn () => DB::table('service_translations')->insert([...$row, 'description' => ' ']),
            fn () => DB::table('service_translations')->insert([...$row, 'description' => str_repeat('x', 4001)]),
            fn () => DB::table('service_translations')->where('service_id', $this->service->id)->update(['service_id' => $other->id]),
            fn () => DB::table('service_translations')->where('service_id', $this->service->id)->update(['locale_code' => 'ps-AF']),
        ];

        foreach ($writes as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Expected the database to refuse write {$index}.");
            } catch (QueryException) {
                $this->assertDatabaseCount('service_translations', 1);
            }
        }
    }

    private function grant(User $user, string $code): void
    {
        $role = DB::table('roles')->insertGetId(['code' => 'r'.$user->id.'p'.crc32($code), 'name' => $user->id.' '.$code, 'scope' => 'platform']);
        app(PermissionCatalog::class)->sync(true);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
    }
}
