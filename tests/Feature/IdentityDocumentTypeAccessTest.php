<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeService;
use App\Services\Patients\PatientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 092 identity_document_types: permissions, audit with field names, usage hint and the optional-document rule. */
class IdentityDocumentTypeAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [Permission::VIEW_IDENTITY_DOCUMENT_TYPES, Permission::CREATE_IDENTITY_DOCUMENT_TYPES, Permission::UPDATE_IDENTITY_DOCUMENT_TYPES];

    private const BASE = '/platform/master-data/identity-document-types';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => false]);
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'DE', 'iso3' => 'DEU', 'english_name' => 'Germany', 'is_active' => true],
        ]);
    }

    /** @param list<string> $codes */
    private function login(array $codes = self::ALL, string $scope = 'platform', bool $active = true): User
    {
        $user = User::factory()->create(['scope' => $scope, 'is_active' => $active]);
        if ($scope === 'platform') {
            $role = DB::table('roles')->insertGetId(['code' => 'idt_'.$user->id, 'name' => 'Document types '.$user->id, 'scope' => 'platform', 'is_system' => false]);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
            foreach ($codes as $code) {
                $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
                DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
            }
        }
        $this->actingAs($user);

        return $user;
    }

    private function type(string $code = 'NATIONAL_ID', string $country = 'AF'): IdentityDocumentType
    {
        return IdentityDocumentType::factory()->create(['country_code' => $country, 'code' => $code, 'name' => 'Synthetic name']);
    }

    public function test_each_action_needs_the_view_permission_and_its_own_and_defaults_to_deny(): void
    {
        $type = $this->type();
        $create = ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Passport'];

        $this->login([]);
        $this->get(self::BASE)->assertForbidden();

        $this->login([Permission::CREATE_IDENTITY_DOCUMENT_TYPES, Permission::UPDATE_IDENTITY_DOCUMENT_TYPES]);
        $this->get(self::BASE)->assertForbidden();
        $this->post(self::BASE, $create)->assertForbidden();
        $this->put(self::BASE."/{$type->id}", ['name' => 'X'])->assertForbidden();
        $this->patch(self::BASE."/{$type->id}/status", ['is_active' => false])->assertForbidden();
        $this->get(self::BASE.'/export/xlsx?country=AF')->assertForbidden();

        $this->login([Permission::VIEW_IDENTITY_DOCUMENT_TYPES]);
        $this->get(self::BASE)->assertOk();
        $this->post(self::BASE, $create)->assertForbidden();
        $this->put(self::BASE."/{$type->id}", ['name' => 'X'])->assertForbidden();
        $this->patch(self::BASE."/{$type->id}/status", ['is_active' => false])->assertForbidden();

        $this->login([Permission::VIEW_IDENTITY_DOCUMENT_TYPES, Permission::CREATE_IDENTITY_DOCUMENT_TYPES]);
        $this->post(self::BASE, $create)->assertRedirect();
        $this->put(self::BASE."/{$type->id}", ['name' => 'X'])->assertForbidden();

        $this->login([Permission::VIEW_IDENTITY_DOCUMENT_TYPES, Permission::UPDATE_IDENTITY_DOCUMENT_TYPES]);
        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'OTHER', 'name' => 'Other'])->assertForbidden();
        $this->put(self::BASE."/{$type->id}", ['name' => 'Renamed'])->assertRedirect();
        $this->patch(self::BASE."/{$type->id}/status", ['is_active' => false])->assertRedirect();

        $this->assertDatabaseMissing('identity_document_types', ['code' => 'OTHER']);
    }

    public function test_the_owner_passes_while_the_open_access_switch_clinic_and_inactive_accounts_do_not(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner)->get(self::BASE)->assertOk();

        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null]);
        $this->actingAs(User::factory()->create())->get(self::BASE)->assertForbidden();

        $this->login(self::ALL, 'clinic');
        $this->get(self::BASE)->assertForbidden();

        $this->login(self::ALL, 'platform', false);
        $this->get(self::BASE)->assertForbidden();
    }

    public function test_the_page_carries_its_abilities_usage_counts_and_the_sidebar_flag(): void
    {
        $type = $this->type();
        $unused = $this->type('PASSPORT');

        $this->login([Permission::VIEW_IDENTITY_DOCUMENT_TYPES]);
        $this->get(self::BASE.'?country=AF')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])
            ->where('can.viewIdentityDocumentTypes', true)
            ->where('documentTypes.data.0.documents_count', 0));

        $this->assertSame([$type->id => 0, $unused->id => 0], app(IdentityDocumentTypeService::class)->documentCounts([$type->id, $unused->id]));

        $this->login();
        $this->get(self::BASE)->assertInertia(fn (Assert $page) => $page->where('abilities', ['view' => true, 'create' => true, 'update' => true]));

        $this->login([Permission::UPDATE_IDENTITY_DOCUMENT_TYPES]);
        $this->get(self::BASE)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
    }

    public function test_usage_counts_real_documents_and_is_unknown_when_the_table_cannot_be_read(): void
    {
        $type = $this->type();
        $service = app(IdentityDocumentTypeService::class);

        DB::statement('PRAGMA foreign_keys = OFF');
        DB::statement('DROP TABLE patient_identity_documents');
        DB::statement('PRAGMA foreign_keys = ON');

        $this->assertSame([$type->id => null], $service->documentCounts([$type->id]), 'Unknown, never zero.');
        $this->assertSame([], $service->documentCounts([]));
    }

    public function test_audit_holds_field_names_and_the_flag_but_never_the_name_or_pattern(): void
    {
        $this->login();
        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Secret label', 'optional_format_regex' => '[A-Z]\d{7}'])->assertRedirect();
        $id = (int) DB::table('identity_document_types')->where('code', 'PASSPORT')->value('id');
        $this->put(self::BASE."/$id", ['name' => 'Another secret label', 'optional_format_regex' => '\d{9}'])->assertRedirect();
        $this->put(self::BASE."/$id", ['name' => 'Another secret label', 'optional_format_regex' => '\d{9}'])->assertRedirect();
        $this->patch(self::BASE."/$id/status", ['is_active' => false])->assertRedirect();
        $this->patch(self::BASE."/$id/status", ['is_active' => false])->assertRedirect();
        $this->patch(self::BASE."/$id/status", ['is_active' => true])->assertRedirect();

        $logs = AuditLog::where('entity_type', 'identity_document_type')->orderBy('id')->get();
        $this->assertSame(['identity_document_type.created', 'identity_document_type.updated', 'identity_document_type.deactivated', 'identity_document_type.activated'], $logs->pluck('action')->all(), 'An unchanged save records nothing.');
        foreach ($logs as $log) {
            $this->assertSame((string) $id, (string) $log->entity_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }

        $rows = fn (string $action) => DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->where('action', $action)->pluck('id'))->orderBy('id')
            ->get(['field', 'old_value', 'new_value'])->map(fn ($row) => [$row->field, $row->old_value, $row->new_value])->all();
        $this->assertSame([['name', null, 'changed'], ['optional_format_regex', null, 'changed']], $rows('identity_document_type.updated'));
        $this->assertSame([['is_active', '1', '0']], $rows('identity_document_type.deactivated'));
        $this->assertSame([['is_active', '0', '1']], $rows('identity_document_type.activated'));

        $dump = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Secret label', 'Another secret', '\\\\d{9}', 'PASSPORT'] as $text) {
            $this->assertStringNotContainsString($text, (string) $dump);
        }
    }

    public function test_a_failed_audit_rolls_back_the_create_the_edit_and_the_status_change(): void
    {
        $this->login();
        $type = $this->type();

        DB::unprepared("CREATE TRIGGER stop_type_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'identity_document_type' BEGIN SELECT RAISE(ABORT, 'test'); END");

        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Passport'])->assertServerError();
        $this->put(self::BASE."/{$type->id}", ['name' => 'Renamed'])->assertServerError();
        $this->patch(self::BASE."/{$type->id}/status", ['is_active' => false])->assertServerError();

        $this->assertSame(1, DB::table('identity_document_types')->count());
        $this->assertDatabaseHas('identity_document_types', ['id' => $type->id, 'name' => 'Synthetic name', 'is_active' => true]);
    }

    public function test_reactivation_is_refused_while_the_country_is_inactive_and_duplicates_stay_refused(): void
    {
        $this->login();
        $type = IdentityDocumentType::factory()->inactive()->create(['country_code' => 'DE', 'code' => 'PASSPORT']);
        DB::table('countries')->where('iso2', 'DE')->update(['is_active' => false]);

        $this->patch(self::BASE."/{$type->id}/status", ['is_active' => true])->assertSessionHasErrors('is_active');
        $this->assertDatabaseHas('identity_document_types', ['id' => $type->id, 'is_active' => false]);

        $this->post(self::BASE, ['country_code' => 'DE', 'code' => 'PASSPORT', 'name' => 'Duplicate'])->assertSessionHasErrors('code');
        $this->post(self::BASE, ['country_code' => 'AF', 'code' => 'PASSPORT', 'name' => 'Same code, other country'])->assertSessionHasNoErrors();
    }

    public function test_a_patient_is_registered_with_no_document_and_with_no_document_types_at_all(): void
    {
        $this->assertSame(0, DB::table('identity_document_types')->count());
        $this->ensureClinic(50);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'TEST', 'name' => 'Test branch']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $staff->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId(['code' => 'idt_staff', 'name' => 'Staff', 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        foreach ([Permission::VIEW_PATIENTS, Permission::CREATE_PATIENTS] as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        $result = app(PatientService::class)->register($staff, ClinicBranch::query()->findOrFail($branch), [
            'first_name' => 'Synthetic', 'last_name' => 'Example', 'birth_date' => '1990-02-01', 'birth_date_precision' => 'month',
        ]);

        $this->assertGreaterThan(0, $result['patient']->id);
        $this->assertSame(0, DB::table('patient_identity_documents')->count());
        $this->assertSame(0, DB::table('identity_document_types')->count());
    }

    public function test_the_service_still_rejects_invalid_input_before_writing(): void
    {
        $this->expectException(ValidationException::class);
        app(IdentityDocumentTypeService::class)->create(['country_code' => 'AF', 'code' => 'lower', 'name' => 'Bad']);
    }

    public function test_document_translation_permissions_are_independent_and_protect_both_write_paths(): void
    {
        $type = $this->type();
        DB::table('locales')->insert(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        $url = self::BASE."/{$type->id}";
        $create = ['translations' => [['action' => 'create', 'locale_code' => 'en', 'display_name' => 'English']]];
        $update = ['translations' => [['action' => 'update', 'locale_code' => 'en', 'display_name' => 'Changed', 'expected_name' => 'English']]];
        $view = [...self::ALL, Permission::VIEW_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS];
        $this->login([...self::ALL, Permission::MANAGE_MASTER_DATA]);
        $this->put($url, ['name' => 'Denied'] + $create)->assertForbidden();
        $this->put("$url/translations", $create)->assertForbidden();
        $this->login([...$view, Permission::CREATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS]);
        $this->put("$url/translations", $create)->assertSessionHasNoErrors()->assertRedirect();
        $this->put("$url/translations", $update)->assertForbidden();
        $this->login(self::ALL);
        $this->get(self::BASE.'?country=AF')->assertInertia(fn (Assert $page) => $page
            ->where('translationData.abilities.view', false)->missing('translationData.translations')
            ->missing('translationData.removed')->missing('translationData.localized'));
        $this->login($view);
        $this->put("$url/translations", $update)->assertForbidden();
        $this->login([...$view, Permission::UPDATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS]);
        $this->put("$url/translations", $create)->assertForbidden();
        $this->put("$url/translations", $update)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('identity_document_type_translations', ['display_name' => 'Changed']);
    }
}
