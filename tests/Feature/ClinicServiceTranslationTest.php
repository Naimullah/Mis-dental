<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\ClinicServices\ClinicServiceTranslation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicServiceTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/services';

    private User $owner;

    private ClinicService $service;

    private string $translation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        foreach (['fa-AF' => 'Dari', 'ps-AF' => 'Pashto'] as $code => $name) {
            DB::table('locales')->insertOrIgnore(['code' => $code, 'english_name' => $name, 'text_direction' => 'RTL', 'is_active' => true]);
        }
        // Clinic 50 uses Dari; Pashto is active on the platform but not enabled for the clinic.
        DB::table('clinic_supported_locales')->updateOrInsert(
            ['clinic_id' => 50, 'locale_code' => 'fa-AF'], ['is_enabled' => true, 'is_default' => false]);
        DB::table('clinic_supported_locales')->where(['clinic_id' => 50, 'locale_code' => 'ps-AF'])->delete();
        $this->service = ClinicService::factory()->create(['clinic_id' => 50, 'display_name' => 'Cleaning']);
        $this->translation = self::URL."/{$this->service->id}/translations/fa-AF";
    }

    public function test_save_change_remove_list_search_and_signed_audit(): void
    {
        $this->actingAs($this->owner);
        $input = ['display_name' => ' پاک‌کاری ', 'description' => "سطر اول\r\nسطر دوم"];

        $this->put($this->translation, $input)->assertSessionHasNoErrors();
        $this->put($this->translation, $input)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_service_translations',
            ['clinic_id' => 50, 'display_name' => 'پاک‌کاری', 'description' => "سطر اول\nسطر دوم"]);
        $this->withSession(['locale' => 'fa-AF'])->get(self::URL.'?q='.urlencode('پاک'))->assertInertia(fn (Assert $page) => $page
            ->has('services.data', 1)->where('services.data.0.localized_name', 'پاک‌کاری')
            ->where('services.data.0.translations.0.locale_code', 'fa-AF')
            ->where('translationLocales', fn ($locales) => collect($locales)->pluck('is_active', 'code')->only(['fa-AF', 'ps-AF'])->all()
                === ['fa-AF' => true, 'ps-AF' => false]));

        $this->put($this->translation, ['display_name' => 'پاک‌کاری', 'description' => null])->assertSessionHasNoErrors();
        $this->delete($this->translation)->assertSessionHasNoErrors();
        $this->delete($this->translation)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('clinic_service_translations', ['deleted_at' => null]);

        $events = AuditLog::query()->where('entity_type', 'clinic_service_translation')->orderBy('id')->get();
        $this->assertSame(
            ['clinic.service_translation_created', 'clinic.service_translation_updated', 'clinic.service_translation_removed'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $this->assertSame(50, (int) $event->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_language_clinic_and_input_rules(): void
    {
        $this->actingAs($this->owner);
        $valid = ['display_name' => 'Name', 'description' => null];

        $this->put(self::URL."/{$this->service->id}/translations/ps-AF", $valid)->assertSessionHasErrors('locale_code');
        $this->put($this->translation, [...$valid, 'display_name' => str_repeat('x', 181)])->assertSessionHasErrors('display_name');
        $this->put($this->translation, [...$valid, 'description' => str_repeat('x', 4001)])->assertSessionHasErrors('description');
        $other = str_replace('/50/', '/51/', $this->translation);
        $this->put($other, $valid)->assertNotFound();
        $this->delete($other)->assertNotFound();
        $this->assertDatabaseCount('clinic_service_translations', 0);

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->put($this->translation, $valid)->assertSessionHasErrors('locale_code');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canManageTranslations', false)->has('translationLocales', 0));
    }

    public function test_translating_is_its_own_permission(): void
    {
        $input = ['display_name' => 'New', 'description' => null];

        $manager = User::factory()->create();
        $this->grant($manager, Permission::MANAGE_CLINIC_SERVICES);
        $this->actingAs($manager)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canManageTranslations', false)->has('translationLocales', 0)->missing('services.data.0.translations'));
        $this->put($this->translation, $input)->assertForbidden();
        $this->delete($this->translation)->assertForbidden();

        $translator = User::factory()->create();
        $this->grant($translator, Permission::VIEW_CLINIC_SERVICES);
        $this->grant($translator, Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS);
        $this->actingAs($translator)->put($this->translation, $input)->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$this->service->id}/status", ['is_active' => false])->assertForbidden();

        $only = User::factory()->create();
        $this->grant($only, Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS);
        $this->actingAs($only)->put($this->translation, $input)->assertForbidden();
    }

    public function test_database_keeps_a_translation_in_its_clinic(): void
    {
        $key = ['clinic_id' => 50, 'clinic_service_id' => $this->service->id, 'locale_code' => 'fa-AF'];
        ClinicServiceTranslation::factory()->create($key);
        $foreign = ClinicService::factory()->create(['clinic_id' => 51]);
        $row = ['clinic_id' => 51, 'clinic_service_id' => $foreign->id, 'locale_code' => 'fa-AF', 'display_name' => 'Name'];
        $writes = [
            fn () => DB::table('clinic_service_translations')->insert([...$row, 'clinic_id' => 50]),
            fn () => DB::table('clinic_service_translations')->insert([...$row, 'locale_code' => 'de']),
            fn () => DB::table('clinic_service_translations')->insert([...$row, 'display_name' => ' ']),
            fn () => DB::table('clinic_service_translations')->insert([...$row, 'description' => ' ']),
            fn () => DB::table('clinic_service_translations')->where($key)->update(['clinic_id' => 51, 'clinic_service_id' => $foreign->id]),
            fn () => DB::table('clinic_service_translations')->where($key)->update(['locale_code' => 'ps-AF']),
        ];

        foreach ($writes as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Expected the database to refuse write {$index}.");
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_service_translations', 1);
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
