<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\MedicalConditions\MedicalConditionTranslations;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\LocaleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MedicalConditionTranslationAccessTest extends TestCase
{
    use RefreshDatabase;

    private const GRANTS = [
        Permission::VIEW_MEDICAL_CONDITIONS,
        Permission::VIEW_MEDICAL_CONDITION_TRANSLATIONS,
        Permission::CREATE_MEDICAL_CONDITION_TRANSLATIONS,
        Permission::UPDATE_MEDICAL_CONDITION_TRANSLATIONS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LocaleSeeder::class);
        app(PermissionCatalog::class)->sync(true);
    }

    private function platform(array $grants = self::GRANTS): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'code' => 'trans_'.$user->id, 'name' => 'Test staff', 'scope' => 'platform', 'is_system' => false,
        ]);
        $user->roles()->attach($role, ['assigned_at' => now(), 'assigned_by' => User::factory()->create()->id]);
        foreach (Permission::whereIn('code', $grants)->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }

        return $user;
    }

    private function url(MedicalCondition $condition, string $locale = ''): string
    {
        return "/platform/master-data/medical-conditions/{$condition->id}/translations".($locale === '' ? '' : "/$locale");
    }

    public function test_default_deny_and_parent_view_is_required(): void
    {
        $condition = MedicalCondition::factory()->create();
        $this->actingAs($this->platform([]))->getJson($this->url($condition))->assertForbidden();
        $this->actingAs($this->platform([Permission::VIEW_MEDICAL_CONDITION_TRANSLATIONS]))
            ->getJson($this->url($condition))->assertForbidden();
        $reader = $this->platform([Permission::VIEW_MEDICAL_CONDITIONS, Permission::VIEW_MEDICAL_CONDITION_TRANSLATIONS]);
        $this->actingAs($reader)->getJson($this->url($condition))->assertOk()->assertJsonPath('data', []);
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'X'])->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(MedicalConditionTranslations::class)->save($reader, $condition->id, 'en', ['display_name' => 'X']);
    }

    public function test_create_update_are_audited_without_label_text_and_unchanged_saves_are_silent(): void
    {
        $condition = MedicalCondition::factory()->create();
        $this->actingAs($this->platform());
        $this->putJson($this->url($condition, 'fa-AF'), ['display_name' => '  دیابت  ', 'description' => ''])->assertStatus(303);
        $this->assertDatabaseHas('medical_condition_translations', [
            'condition_id' => $condition->id, 'locale_code' => 'fa-AF', 'display_name' => 'دیابت', 'description' => null]);
        $this->putJson($this->url($condition, 'fa-AF'), ['display_name' => 'دیابت'])->assertStatus(303);
        $this->putJson($this->url($condition, 'fa-AF'), ['display_name' => 'قند', 'description' => 'Note'])->assertStatus(303);
        $this->assertDatabaseCount('medical_condition_translations', 1);
        $this->getJson($this->url($condition))->assertJsonPath('data.0.display_name', 'قند');

        $logs = AuditLog::whereIn('action', ['medical_condition_translation.created', 'medical_condition_translation.updated'])->get();
        $this->assertEqualsCanonicalizing(['medical_condition_translation.created', 'medical_condition_translation.updated'],
            $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertStringNotContainsString('قند', json_encode($log->getAttributes(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_create_only_and_update_only_grants_are_distinct(): void
    {
        $condition = MedicalCondition::factory()->create();
        $base = [Permission::VIEW_MEDICAL_CONDITIONS, Permission::VIEW_MEDICAL_CONDITION_TRANSLATIONS];
        $this->actingAs($this->platform([...$base, Permission::UPDATE_MEDICAL_CONDITION_TRANSLATIONS]))
            ->putJson($this->url($condition, 'en'), ['display_name' => 'A'])->assertForbidden();
        $this->actingAs($this->platform([...$base, Permission::CREATE_MEDICAL_CONDITION_TRANSLATIONS]))
            ->putJson($this->url($condition, 'en'), ['display_name' => 'A'])->assertStatus(303);
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'B'])->assertForbidden();
        $this->assertSame('A', DB::table('medical_condition_translations')->value('display_name'));
    }

    public function test_validation_unknown_language_and_active_parent_are_rejected(): void
    {
        $condition = MedicalCondition::factory()->create();
        $this->actingAs($this->platform());
        foreach ([[''], [str_repeat('Y', 161)], ["Bad\0name"]] as [$name]) {
            $this->putJson($this->url($condition, 'en'), ['display_name' => $name])->assertUnprocessable()
                ->assertJsonValidationErrors('display_name');
        }
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'A', 'description' => str_repeat('Z', 5001)])
            ->assertJsonValidationErrors('description');
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'A', 'locale_code' => 'fa-AF'])
            ->assertJsonValidationErrors('locale_code');
        $this->putJson($this->url($condition, 'xx'), ['display_name' => 'A'])->assertJsonValidationErrors('locale');
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => false]);
        $this->putJson($this->url($condition, 'ps-AF'), ['display_name' => 'A'])->assertJsonValidationErrors('locale');
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'A'])->assertStatus(303);
        $condition->forceFill(['is_active' => true])->saveQuietly();
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'B'])->assertJsonValidationErrors('condition');
        $this->assertSame('A', DB::table('medical_condition_translations')->value('display_name'));
        $this->putJson($this->url($condition, 'en'), ['display_name' => 'A'])->assertJsonValidationErrors('condition');
    }

    public function test_condition_screen_receives_translation_abilities_and_active_languages(): void
    {
        $this->withoutVite();
        $url = '/platform/master-data/medical-conditions';
        $this->actingAs($this->platform())->get($url)->assertInertia(fn ($page) => $page
            ->where('translationAbilities', ['view' => true, 'create' => true, 'update' => true])
            ->has('locales', 3)->where('locales.1.code', 'fa-AF')->where('locales.1.text_direction', 'RTL'));
        $this->actingAs($this->platform([Permission::VIEW_MEDICAL_CONDITIONS]))->get($url)
            ->assertInertia(fn ($page) => $page
                ->where('translationAbilities', ['view' => false, 'create' => false, 'update' => false]));
    }

    public function test_label_falls_back_to_default_language_then_condition_name(): void
    {
        $condition = MedicalCondition::factory()->create(['name' => 'Base name']);
        $this->assertSame('Base name', MedicalConditionTranslations::label($condition->id, 'fa-AF'));
        $actor = $this->platform();
        $service = app(MedicalConditionTranslations::class);
        $service->save($actor, $condition->id, 'en', ['display_name' => 'English label']);
        $this->assertSame('English label', MedicalConditionTranslations::label($condition->id, 'fa-AF'));
        $service->save($actor, $condition->id, 'fa-AF', ['display_name' => 'Dari label']);
        $this->assertSame('Dari label', MedicalConditionTranslations::label($condition->id, 'fa-AF'));
        $this->assertSame('English label', MedicalConditionTranslations::label($condition->id, 'ps-AF'));
    }

    public function test_failed_audit_rolls_back_the_write(): void
    {
        $condition = MedicalCondition::factory()->create();
        $actor = $this->platform();
        DB::unprepared("CREATE TRIGGER fail_translation_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'medical_condition_translation.created'
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app(MedicalConditionTranslations::class)->save($actor, $condition->id, 'en', ['display_name' => 'A']);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertDatabaseCount('medical_condition_translations', 0);
        }
    }
}
