<?php

namespace Tests\Feature;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** P05.01: separate create/update grants, named actions, audit values, refusals and the logo key. */
class ClinicAccessWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        DB::table('locales')->insert(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        app(PermissionCatalog::class)->sync(true);
    }

    public function test_create_and_update_are_separate_grants(): void
    {
        $creator = $this->userWith(Permission::CREATE_CLINICS);
        $this->actingAs($creator)->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $clinic = Clinic::query()->sole();
        $this->put(self::URL."/{$clinic->id}", $this->details())->assertForbidden();
        $this->patch(self::URL."/{$clinic->id}/close")->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canCreate', true)->where('canUpdate', false));

        $updater = $this->userWith(Permission::UPDATE_CLINICS);
        $this->actingAs($updater)->post(self::URL, $this->input(['code' => 'OTHER']))->assertForbidden();
        $this->put(self::URL."/{$clinic->id}", $this->details(['name' => 'Renamed']))->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canCreate', false)->where('canUpdate', true));

        $this->assertSame(['Renamed', ClinicStatus::Draft], [$clinic->fresh()->name, $clinic->fresh()->status]);
        $this->assertDatabaseCount('clinics', 1);
        foreach (['clinic.update_refused', 'clinic.close_refused', 'clinic.create_refused'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'result' => 'failure']);
        }
    }

    public function test_changes_keep_old_and_new_values_and_refusals_are_recorded(): void
    {
        $this->actingAs($this->userWith(Permission::MANAGE_CLINICS));
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $id = (int) Clinic::query()->value('id');
        DB::table('clinics')->where('id', $id)->update(['logo_storage_key' => 'private/secret-logo']);

        $this->put(self::URL."/{$id}", $this->details(['name' => 'Renamed']))->assertSessionHasNoErrors();
        $this->assertSame(['name' => ['Smile Dental', 'Renamed']], $this->changes('clinic.updated'));

        $this->post(self::URL, $this->input(['code' => 'kbl-smile']))->assertSessionHasErrors('code');
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.create_refused', 'result' => 'failure', 'entity_id' => null]);

        foreach (['suspend', 'reactivate', 'activate'] as $action) {
            $this->patch(self::URL."/{$id}/{$action}")->assertSessionHasErrors('status');
            $this->assertDatabaseHas('audit_logs', ['action' => "clinic.{$action}_refused", 'clinic_id' => $id]);
        }

        $this->patch(self::URL."/{$id}/close")->assertSessionHasNoErrors();
        $this->assertSame(['status' => ['draft', 'closed']], $this->changes('clinic.closed'));
        $this->patch(self::URL."/{$id}/close")->assertSessionHasErrors('status');
        $this->patch(self::URL."/{$id}/status", ['status' => 'active'])->assertNotFound();

        $this->assertDatabaseCount('clinics', 1);
        $this->assertStringNotContainsString('secret-logo', DB::table('audit_log_changes')->get()->toJson());
        $this->assertArrayNotHasKey('logo_storage_key', Clinic::query()->sole()->toArray());
        $this->assertStringNotContainsString('secret-logo', $this->get(self::URL)->getContent());
    }

    public function test_no_grant_means_a_translated_access_denied_page(): void
    {
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
    }

    public function test_factory_builds_a_valid_draft_clinic(): void
    {
        $this->assertSame(ClinicStatus::Draft, Clinic::factory()->create()->fresh()->status);
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    private function changes(string $action): array
    {
        return DB::table('audit_log_changes')
            ->where('audit_log_id', DB::table('audit_logs')->where('action', $action)->value('id'))
            ->get()->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all();
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'role_'.$user->id, 'name' => 'Role '.$user->id, 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => (int) DB::table('permissions')->where('code', $permission)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        return [
            'name' => 'Smile Dental', 'short_name' => null, 'facility_type' => 'dental_clinic',
            'ownership_type' => 'private', 'default_locale_code' => 'en', ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return ['code' => 'KBL-SMILE', ...$this->details(), ...$overrides];
    }
}
