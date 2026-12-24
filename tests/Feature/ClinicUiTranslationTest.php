<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicUiTranslationOverride;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicUiText;
use App\Services\Clinics\ClinicUiTranslationOverrides;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicUiTranslationTest extends TestCase
{
    use BuildsClinicUiAdmin;
    use RefreshDatabase;

    private const URL = '/clinic/50/ui-translations';

    private const PAYLOAD = ['locale_code' => 'en', 'translation_key' => 'clinic.welcome', 'message_text' => 'Welcome, :clinic'];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->owner = $this->clinicUiAdmin();
    }

    public function test_submission_review_audit_and_stale_revision_protection(): void
    {
        $this->actingAs($this->owner);
        $this->post(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $row = ClinicUiTranslationOverride::query()->sole();
        $oldVersion = $row->reviewVersion();
        $url = self::URL.'/'.$row->id.'/review';
        $this->assertSame('pending', $row->review_status);
        $this->put(self::URL.'/'.$row->id, [...self::PAYLOAD, 'version' => $oldVersion, 'message_text' => 'Greetings, :clinic'])->assertSessionHasNoErrors();
        $this->patch($url, ['decision' => 'approved', 'version' => $oldVersion])->assertSessionHasErrors('decision');
        $this->patch($url, ['decision' => 'approved', 'version' => $row->fresh()->reviewVersion()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_ui_translation_overrides', ['id' => $row->id, 'review_status' => 'approved', 'reviewed_by_user_id' => $this->owner->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.ui_translation_approved', 'clinic_id' => 50]);
        $this->get(self::URL.'?status=approved&q=Greetings&sort=translation_key')->assertInertia(fn (Assert $page) => $page
            ->has('overrides.data', 1)->where('overrides.data.0.message_text', 'Greetings, :clinic')->missing('translations.clinic.welcome'));
        $this->put(self::URL.'/'.$row->id, [...self::PAYLOAD, 'version' => $row->fresh()->reviewVersion()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_ui_translation_overrides', ['id' => $row->id, 'review_status' => 'pending', 'reviewed_by_user_id' => null]);
        $this->patch($url, ['decision' => 'rejected', 'version' => $row->fresh()->reviewVersion()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.ui_translation_rejected', 'clinic_id' => 50]);
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'clinic.ui_translation_submitted')->count());
    }

    public function test_clinic_scope_permissions_and_validation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(self::URL)->assertForbidden();
        $this->actingAs($this->owner)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canEdit', true)->where('canReview', true));
        $this->revoke(Permission::REVIEW_CLINIC_UI_TRANSLATIONS_SCOPED);
        $this->post(self::URL, [...self::PAYLOAD, 'message_text' => '<b>:clinic</b>'])->assertSessionHasErrors('message_text');
        $this->post(self::URL, [...self::PAYLOAD, 'message_text' => 'Missing placeholder'])->assertSessionHasErrors('message_text');
        $this->post(self::URL, [...self::PAYLOAD, 'locale_code' => 'zz'])->assertSessionHasErrors('locale_code');
        $this->post(self::URL, [...self::PAYLOAD, 'translation_key' => 'Sign in'])->assertSessionHasErrors('translation_key');
        $this->post(self::URL, [...self::PAYLOAD, 'review_status' => 'approved'])->assertSessionHasErrors('review_status');
        $this->post(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $row = ClinicUiTranslationOverride::query()->sole();
        $change = ['decision' => 'approved', 'version' => $row->reviewVersion()];
        $this->patch(self::URL.'/'.$row->id.'/review', $change)->assertForbidden();
        $this->get('/clinic/51/ui-translations')->assertForbidden();
    }

    private function revoke(string $permission): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $permission)->value('id'))->delete();
    }

    public function test_other_clinic_is_denied_on_both_route_groups_and_foreign_row_ids_are_hidden(): void
    {
        $other = ClinicUiTranslationOverride::factory()->create(['clinic_id' => 51]);
        $version = ['version' => $other->reviewVersion()];
        $this->actingAs($this->owner);
        $url = '/clinic/51/ui-translations';
        $this->get($url)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('overrides'));
        $this->post($url, self::PAYLOAD)->assertForbidden();
        $this->put($url.'/'.$other->id, self::PAYLOAD + $version)->assertForbidden();
        $this->patch($url.'/'.$other->id.'/review', $version + ['decision' => 'approved'])->assertForbidden();
        $this->delete($url.'/'.$other->id, $version)->assertForbidden();
        $this->patch($url.'/'.$other->id.'/restore', $version)->assertForbidden();
        $old = '/platform/tenants/clinics/51/ui-translations';
        $this->get($old)->assertForbidden();
        $this->put($old, self::PAYLOAD)->assertForbidden();
        $this->patch($old.'/'.$other->id.'/review', $version + ['decision' => 'approved'])->assertForbidden();

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('overrides.data', 0)
            ->where('clinicContext.uiTranslations', true));
        $foreign = self::URL.'/'.$other->id;
        $this->put($foreign, self::PAYLOAD + $version)->assertNotFound();
        $this->patch($foreign.'/review', $version + ['decision' => 'approved'])->assertNotFound();
        $this->delete($foreign, $version)->assertNotFound();
        $this->assertFalse($other->fresh()->trashed());
        $other->delete();
        $this->patch($foreign.'/restore', ['version' => $other->fresh()->reviewVersion()])->assertNotFound();
        $this->get(self::URL.'?archived=1')->assertInertia(fn (Assert $page) => $page->has('overrides.data', 0));
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'clinic_ui_translation']);
    }

    public function test_permissions_are_independent_and_platform_access_is_insufficient(): void
    {
        $platform = User::factory()->create(['scope' => 'platform']);
        config(['role-permissions.owner_user_id' => $platform->id]);
        $legacy = '/platform/tenants/clinics/50/ui-translations';
        $this->actingAs($platform)->get($legacy)->assertForbidden();
        $this->put($legacy, self::PAYLOAD)->assertForbidden();
        $this->actingAs($this->owner)->post(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $row = ClinicUiTranslationOverride::query()->sole();
        $url = self::URL.'/'.$row->id;
        $this->revoke(Permission::CREATE_CLINIC_UI_TRANSLATIONS_SCOPED);
        $this->post(self::URL, [...self::PAYLOAD, 'translation_key' => 'clinic.contact'])->assertForbidden();
        $change = [...self::PAYLOAD, 'message_text' => 'Hi :clinic'];
        $this->put($url, $change + ['version' => $row->reviewVersion()])->assertSessionHasNoErrors();
        $row->refresh();
        $this->assertSame('Hi :clinic', $row->message_text);
        $this->assertSame(2, DB::table('audit_logs')->where([
            'action' => 'clinic.ui_translation_submitted', 'clinic_id' => 50, 'actor_id' => $this->owner->id,
            'entity_id' => (string) $row->id, 'scope' => 'clinic',
        ])->count());
        $this->revoke(Permission::UPDATE_CLINIC_UI_TRANSLATIONS_SCOPED);
        $this->put($url, self::PAYLOAD + ['version' => $row->reviewVersion()])->assertForbidden();
        $this->put($legacy, self::PAYLOAD)->assertForbidden();
        $this->revoke(Permission::DELETE_CLINIC_UI_TRANSLATIONS_SCOPED);
        $this->delete($url, ['version' => $row->reviewVersion()])->assertForbidden();
        $this->revoke(Permission::RESTORE_CLINIC_UI_TRANSLATIONS_SCOPED);
        $this->patch($url.'/restore', ['version' => $row->reviewVersion()])->assertForbidden();
        $this->revoke(Permission::VIEW_CLINIC_UI_TRANSLATIONS_SCOPED);
        $this->get(self::URL)->assertForbidden();
    }

    public function test_archive_reserves_identity_and_restore_requires_fresh_review(): void
    {
        $this->actingAs($this->owner);
        $row = ClinicUiTranslationOverride::factory()->create([
            'clinic_id' => 50, 'review_status' => 'approved', 'reviewed_by_user_id' => $this->owner->id,
        ]);
        $url = self::URL.'/'.$row->id;
        $version = ['version' => $row->reviewVersion()];
        config(['clinic_ui_retention.held_ids' => [$row->id]]);
        $this->delete($url, $version)->assertSessionHasErrors('translation_key');
        config(['clinic_ui_retention.held_ids' => [], 'clinic_ui_retention.protected_keys' => ['clinic.welcome']]);
        $this->delete($url, $version)->assertSessionHasErrors('translation_key');
        config(['clinic_ui_retention.protected_keys' => []]);
        $this->delete($url, $version)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($row);
        $this->assertFalse($row->forceDelete());
        $this->assertSame('Welcome to Noor', app(ClinicUiText::class)->get(Clinic::findOrFail(50), 'clinic.welcome', ['clinic' => 'Noor'], 'en'));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('overrides.data', 0));
        $this->get(self::URL.'?archived=1')->assertInertia(fn (Assert $page) => $page->has('overrides.data', 1));
        $this->post(self::URL, self::PAYLOAD)->assertSessionHasErrors('translation_key');
        $this->patch($url.'/restore', $version)->assertSessionHasErrors('version');
        $archived = ['version' => $row->fresh()->reviewVersion()];
        $locale = DB::table('clinic_supported_locales')->where(['clinic_id' => 50, 'locale_code' => 'en']);
        $locale->update(['is_default' => false, 'is_enabled' => false]);
        $this->patch($url.'/restore', $archived)->assertSessionHasErrors('locale_code');
        $locale->update(['is_enabled' => true]);
        $this->patch($url.'/restore', $archived)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_ui_translation_overrides', [
            'id' => $row->id, 'deleted_at' => null, 'review_status' => 'pending', 'reviewed_by_user_id' => null,
        ]);
        foreach (['archived', 'restored'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.ui_translation_'.$event, 'actor_id' => $this->owner->id,
                'entity_id' => (string) $row->id, 'clinic_id' => 50]);
        }
    }

    public function test_list_filters_and_paging_stay_scoped(): void
    {
        foreach (range(10, 30) as $i) {
            ClinicUiTranslationOverride::factory()->create(['clinic_id' => 50, 'translation_key' => 'clinic.test.'.$i]);
        }
        ClinicUiTranslationOverride::factory()->create(['clinic_id' => 51, 'translation_key' => 'clinic.test.31']);
        $this->actingAs($this->owner)->get(self::URL.'?locale=en&status=pending&sort=translation_key&direction=asc&q=test&page=2')
            ->assertInertia(fn (Assert $page) => $page->where('overrides.total', 21)->has('overrides.data', 1)
                ->where('overrides.data.0.translation_key', 'clinic.test.30'));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->has('overrides.data', 0));
    }

    public function test_failed_audit_rolls_back_the_submission(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger for a simulated audit failure.');
        }
        DB::statement("CREATE TEMP TRIGGER fail_override_audit BEFORE INSERT ON audit_logs
            WHEN NEW.entity_type = 'clinic_ui_translation' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            app(ClinicUiTranslationOverrides::class)->save($this->owner, Clinic::findOrFail(50), self::PAYLOAD);
            $this->fail('The failed audit should abort the submission.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('audit failure', $error->getMessage());
            $this->assertDatabaseCount('clinic_ui_translation_overrides', 0);
        }
    }

    public function test_migration_preserves_rows_and_refuses_permanent_delete_or_unsafe_rollback(): void
    {
        $migration = require database_path('migrations/clinics/2026_12_23_010500_add_soft_deletes_to_clinic_ui_translation_overrides.php');
        $row = ClinicUiTranslationOverride::factory()->create();
        $migration->down();
        $migration->up();
        $this->assertSame($row->message_text, $row->fresh()->message_text);
        $row->delete();
        try {
            DB::transaction(fn () => DB::table('clinic_ui_translation_overrides')->where('id', $row->id)->delete());
            $this->fail('A permanent delete was allowed.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('must be archived', $error->getMessage());
        }
        $this->assertSoftDeleted($row);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Rolling back would make archived translations visible again.');
        $migration->down();
    }

    public function test_database_enforces_unique_identity_and_review_consistency(): void
    {
        $this->actingAs($this->owner)->post(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $row = [...self::PAYLOAD, 'clinic_id' => 50, 'review_status' => 'pending'];
        foreach ([
            $row, [...$row, 'clinic_id' => 999],
            [...$row, 'locale_code' => 'zz'],
            [...$row, 'translation_key' => 'clinic.contact', 'review_status' => 'approved'],
            [...$row, 'translation_key' => 'clinic.contact', 'reviewed_by_user_id' => $this->owner->id],
            [...$row, 'translation_key' => 'clinic.contact', 'review_status' => 'approved', 'reviewed_by_user_id' => 999],
        ] as $invalid) {
            try {
                DB::transaction(fn () => DB::table('clinic_ui_translation_overrides')->insert($invalid));
                $this->fail('The database accepted an invalid override.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_ui_translation_overrides', 1);
            }
        }
    }
}
