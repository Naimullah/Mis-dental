<?php

namespace Tests\Feature;

use App\Models\Clinics\ClinicUiTranslationOverride;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicUiTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/ui-translations';

    private const PAYLOAD = ['locale_code' => 'en', 'translation_key' => 'clinic.welcome', 'message_text' => 'Welcome, :clinic'];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_submission_review_audit_and_stale_revision_protection(): void
    {
        $this->actingAs($this->owner);
        $this->put(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $row = ClinicUiTranslationOverride::query()->sole();
        $oldVersion = $row->reviewVersion();
        $url = self::URL.'/'.$row->id.'/review';
        $this->assertSame('pending', $row->review_status);
        $this->put(self::URL, [...self::PAYLOAD, 'message_text' => 'Greetings, :clinic'])->assertSessionHasNoErrors();
        $this->patch($url, ['decision' => 'approved', 'version' => $oldVersion])->assertSessionHasErrors('decision');
        $this->patch($url, ['decision' => 'approved', 'version' => $row->fresh()->reviewVersion()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_ui_translation_overrides', ['id' => $row->id, 'review_status' => 'approved', 'reviewed_by_user_id' => $this->owner->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.ui_translation_approved', 'clinic_id' => 50]);
        $this->get(self::URL.'?status=approved&q=Greetings&sort=translation_key')->assertInertia(fn (Assert $page) => $page
            ->has('overrides.data', 1)->where('overrides.data.0.message_text', 'Greetings, :clinic')->missing('translations.clinic.welcome'));
        $this->put(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_ui_translation_overrides', ['id' => $row->id, 'review_status' => 'pending', 'reviewed_by_user_id' => null]);
        $this->patch($url, ['decision' => 'rejected', 'version' => $row->fresh()->reviewVersion()])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.ui_translation_rejected', 'clinic_id' => 50]);
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'clinic.ui_translation_submitted')->count());
    }

    public function test_clinic_scope_permissions_and_validation(): void
    {
        $user = User::factory()->create();
        app(PermissionCatalog::class)->sync(true);
        $this->actingAs($user)->get(self::URL)->assertForbidden();
        $role = DB::table('roles')->insertGetId(['code' => 'clinic_copy_editor', 'name' => 'Clinic copy editor', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert([
            'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', Permission::EDIT_CLINIC_UI_TRANSLATIONS)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canEdit', true)->where('canReview', false));
        $this->put(self::URL, [...self::PAYLOAD, 'message_text' => '<b>:clinic</b>'])->assertSessionHasErrors('message_text');
        $this->put(self::URL, [...self::PAYLOAD, 'message_text' => 'Missing placeholder'])->assertSessionHasErrors('message_text');
        $this->put(self::URL, [...self::PAYLOAD, 'locale_code' => 'zz'])->assertSessionHasErrors('locale_code');
        $this->put(self::URL, [...self::PAYLOAD, 'translation_key' => 'Sign in'])->assertSessionHasErrors('translation_key');
        $this->put(self::URL, [...self::PAYLOAD, 'review_status' => 'approved'])->assertSessionHasErrors('review_status');
        $this->put(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
        $row = ClinicUiTranslationOverride::query()->sole();
        $change = ['decision' => 'approved', 'version' => $row->reviewVersion()];
        $this->patch(self::URL.'/'.$row->id.'/review', $change)->assertForbidden();
        $other = str_replace('clinics/50', 'clinics/51', self::URL);
        $this->actingAs($this->owner)->patch($other.'/'.$row->id.'/review', $change)->assertNotFound();
        $this->get($other)->assertInertia(fn (Assert $page) => $page->has('overrides.data', 0));
    }

    public function test_database_enforces_unique_identity_and_review_consistency(): void
    {
        $this->actingAs($this->owner)->put(self::URL, self::PAYLOAD)->assertSessionHasNoErrors();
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
