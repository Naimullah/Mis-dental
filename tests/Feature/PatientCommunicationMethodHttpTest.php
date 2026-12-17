<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Patients\PatientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PatientCommunicationMethodHttpTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::CREATE_PATIENTS, Permission::UPDATE_PATIENTS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    public function test_create_list_update_remove_and_restore_through_the_profile(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff);

        $this->post("{$profile}/contact-methods", ['method_type' => 'phone', 'value' => '۰۷۰۰ 123 456', 'is_primary' => true])
            ->assertRedirect($profile)->assertSessionHasNoErrors();
        $id = (int) DB::table('patient_communication_methods')->value('id');

        $this->get($profile)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('clinic/patients/show')
            ->has('contactMethods.data', 1)
            ->where('contactMethods.data.0.value', '۰۷۰۰ 123 456')
            ->where('contactMethods.data.0.is_primary', true)
            ->where('contactMethods.data.0.removed', false)
            ->missing('contactMethods.data.0.normalized_value'));

        $this->put("{$profile}/contact-methods/{$id}", ['value' => '0700 999 888'])->assertRedirect($profile)->assertSessionHasNoErrors();
        $this->delete("{$profile}/contact-methods/{$id}")->assertRedirect($profile);
        $this->get($profile)->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 0));
        $this->get("{$profile}?contact_removed=1")->assertInertia(fn (Assert $page) => $page
            ->has('contactMethods.data', 1)->where('contactMethods.data.0.removed', true));
        $this->patch("{$profile}/contact-methods/{$id}/restore")->assertRedirect($profile)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_communication_methods', ['id' => $id, 'normalized_value' => '0700999888', 'deleted_at' => null]);
        $this->assertDatabaseHas('patient_access_events', ['patient_id' => $patient, 'action' => 'patient_demographics_updated']);

        $this->from($profile)->post("{$profile}/contact-methods", ['method_type' => 'phone', 'value' => '0700999888'])->assertSessionHasErrors('value');
        $this->from($profile)->post("{$profile}/contact-methods", ['method_type' => 'phone', 'value' => '0700111222', 'clinic_id' => 9])->assertSessionHasErrors('request');
        $this->assertDatabaseCount('patient_communication_methods', 1);
    }

    public function test_search_filter_sort_and_pagination(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff);
        foreach (range(1, 12) as $number) {
            $this->post("{$profile}/contact-methods", ['method_type' => 'phone', 'value' => '07001000'.str_pad((string) $number, 2, '0', STR_PAD_LEFT)]);
        }
        $this->post("{$profile}/contact-methods", ['method_type' => 'email', 'value' => 'synthetic@example.invalid']);

        $this->get($profile)->assertInertia(fn (Assert $page) => $page
            ->has('contactMethods.data', 10)->where('contactMethods.data.0.method_type', 'email')
            ->where('contactMethods.next_page_url', fn (?string $url) => str_contains((string) $url, 'contacts_page=2')));
        $this->get("{$profile}?contacts_page=2")->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 3));
        $this->get("{$profile}?contact_type=email")->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 1));
        $this->get("{$profile}?contact_direction=desc")->assertInertia(fn (Assert $page) => $page->where('contactMethods.data.0.method_type', 'phone'));
        $this->get($profile.'?contact_q='.urlencode('۰۷۰۰ ۱۰۰۰۱۲'))->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 1));
        $this->get("{$profile}?contact_q=SYNTHETIC")->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 1));
        $this->get("{$profile}?contact_q=%25")->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 0));
        $this->from($profile)->get("{$profile}?contact_sort=value")->assertSessionHasErrors('contact_sort');
    }

    public function test_readers_without_the_permissions_and_other_clinics_get_nothing(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff)->post("{$profile}/contact-methods", ['method_type' => 'phone', 'value' => '0700123456']);
        $id = (int) DB::table('patient_communication_methods')->value('id');

        [$registryOnly] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::UPDATE_PATIENTS], $branch->id);
        $this->actingAs($registryOnly);
        $this->get($profile)->assertOk()->assertInertia(fn (Assert $page) => $page->missing('contactMethods'))->assertDontSee('0700123456');
        $this->post("{$profile}/contact-methods", ['method_type' => 'phone', 'value' => '0700000000'])->assertForbidden();

        [$reader] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA], $branch->id);
        $this->actingAs($reader);
        $this->get($profile)->assertInertia(fn (Assert $page) => $page->has('contactMethods.data', 1));
        $this->delete("{$profile}/contact-methods/{$id}")->assertForbidden();

        [$foreigner, $foreignBranch] = $this->staffAt(51);
        $this->actingAs($foreigner);
        $this->delete("{$profile}/contact-methods/{$id}")->assertForbidden();
        $this->delete("/clinics/51/branches/{$foreignBranch->id}/patients/{$patient}/contact-methods/{$id}")->assertNotFound();
        $this->assertDatabaseHas('patient_communication_methods', ['id' => $id, 'deleted_at' => null]);
    }

    /** @return array{0: User, 1: ClinicBranch, 2: int} */
    private function scene(int $clinic): array
    {
        [$staff, $branch] = $this->staffAt($clinic);
        $patient = app(PatientService::class)->register($staff, $branch, [
            'first_name' => 'Synthetic', 'last_name' => 'Example', 'birth_date_precision' => 'unknown',
        ])['patient']->id;

        return [$staff, $branch, $patient];
    }

    /**
     * @param  list<string>|null  $permissions
     * @return array{0: User, 1: ClinicBranch}
     */
    private function staffAt(int $clinic, ?array $permissions = null, ?int $existingBranch = null): array
    {
        $this->ensureClinic($clinic);
        $branch = $existingBranch ?? DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'TEST', 'name' => 'Test branch']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch, 'user_id' => $staff->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'contact_http_'.$staff->id, 'name' => 'Contact staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
        ]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id,
        ]);

        return [$staff, ClinicBranch::query()->findOrFail($branch)];
    }
}
