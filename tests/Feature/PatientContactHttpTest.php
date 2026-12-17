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

class PatientContactHttpTest extends TestCase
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

        $this->post("{$profile}/contacts", $this->input(['phone' => '+۹۳ 700 123 456', 'is_primary' => true, 'is_emergency' => true]))
            ->assertRedirect($profile)->assertSessionHasNoErrors();
        $id = (int) DB::table('patient_contacts')->value('id');

        $this->get($profile)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('clinic/patients/show')
            ->has('patientContacts.data', 1)
            ->where('patientContacts.data.0.contact_name', 'Zarmina Example')
            ->where('patientContacts.data.0.phone', '+93700123456')
            ->where('patientContacts.data.0.relationship', 'sibling')
            ->where('patientContacts.data.0.is_primary', true)
            ->where('patientContacts.data.0.is_emergency', true)
            ->where('patientContacts.data.0.removed', false));

        $this->put("{$profile}/contacts/{$id}", ['email' => 'Z@Example.invalid', 'is_emergency' => false])->assertRedirect($profile)->assertSessionHasNoErrors();
        $this->delete("{$profile}/contacts/{$id}")->assertRedirect($profile);
        $this->get($profile)->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 0));
        $this->get("{$profile}?pc_removed=1")->assertInertia(fn (Assert $page) => $page
            ->has('patientContacts.data', 1)->where('patientContacts.data.0.removed', true));
        $this->patch("{$profile}/contacts/{$id}/restore")->assertRedirect($profile)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_contacts', ['id' => $id, 'email' => 'z@example.invalid', 'is_emergency' => 0, 'deleted_at' => null]);
        $this->assertDatabaseHas('patient_access_events', ['patient_id' => $patient, 'action' => 'patient_demographics_updated']);

        $this->from($profile)->post("{$profile}/contacts", $this->input())->assertSessionHasErrors('contact_name');
        $this->from($profile)->post("{$profile}/contacts", $this->input(['contact_name' => 'Other', 'phone' => '0700123456']))->assertSessionHasErrors('phone');
        $this->from($profile)->post("{$profile}/contacts", $this->input(['contact_name' => 'Other', 'clinic_id' => 9]))->assertSessionHasErrors('request');
        $this->assertDatabaseCount('patient_contacts', 1);
    }

    public function test_search_filter_sort_and_pagination(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff);
        foreach (range(1, 12) as $number) {
            $this->post("{$profile}/contacts", $this->input([
                'contact_name' => 'Person '.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'phone' => '+9370010'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
            ]));
        }
        $this->post("{$profile}/contacts", $this->input(['contact_name' => 'Äli Guardian', 'contact_type' => 'guardian', 'phone' => null, 'email' => 'ali@example.invalid', 'is_emergency' => true, 'is_primary' => true]));

        // The primary contact leads; the rest follow by name.
        $this->get($profile)->assertInertia(fn (Assert $page) => $page
            ->has('patientContacts.data', 10)->where('patientContacts.data.0.contact_name', 'Äli Guardian')
            ->where('patientContacts.data.1.contact_name', 'Person 01')
            ->where('patientContacts.next_page_url', fn (?string $url) => str_contains((string) $url, 'pc_page=2')));
        $this->get("{$profile}?pc_page=2")->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 3));
        $this->get("{$profile}?pc_type=guardian")->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));
        $this->get("{$profile}?pc_emergency=1")->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));
        $this->get("{$profile}?pc_direction=desc")->assertInertia(fn (Assert $page) => $page
            ->where('patientContacts.data.0.contact_name', 'Äli Guardian')->where('patientContacts.data.1.contact_name', 'Person 12'));
        // Unicode case folding, e-mail, Eastern Arabic digits in a number, and literal % or _.
        $this->get($profile.'?pc_q='.urlencode('ÄLI'))->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));
        $this->get("{$profile}?pc_q=ALI@EXAMPLE")->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));
        $this->get($profile.'?pc_q='.urlencode('+۹۳۷۰۰۱۰۰۰۰۳'))->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));
        $this->get("{$profile}?pc_q=%25")->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 0));
        $this->get("{$profile}?pc_q=Person_01")->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 0));
        $this->from($profile)->get("{$profile}?pc_sort=phone")->assertSessionHasErrors('pc_sort');
    }

    public function test_revoked_access_replaces_the_open_profile_without_exposing_contacts(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff)->post("{$profile}/contacts", $this->input())->assertRedirect();
        $id = DB::table('patient_contacts')->sole()->id;
        $this->get($profile)->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));

        DB::table('role_permissions')
            ->where('role_id', DB::table('roles')->where('code', 'contact_http_'.$staff->id)->value('id'))
            ->where('permission_id', Permission::where('code', Permission::VIEW_SENSITIVE_PATIENT_DATA)->sole()->id)
            ->delete();

        foreach (['post' => '', 'put' => "/$id", 'delete' => "/$id", 'patch' => "/$id/restore"] as $method => $suffix) {
            $this->withHeader('X-Inertia', 'true')->{$method}("{$profile}/contacts{$suffix}", $this->input())
                ->assertForbidden()->assertHeader('X-Inertia', 'true')
                ->assertJsonPath('component', 'errors/forbidden')
                ->assertJsonMissingPath('props.patientContacts')->assertJsonMissingPath('props.patient')
                ->assertDontSee('Zarmina')->assertDontSee('700123456');
        }
        $this->assertDatabaseCount('patient_contacts', 1);
        $this->assertDatabaseHas('patient_contacts', ['id' => $id, 'deleted_at' => null]);
    }

    public function test_readers_without_the_permissions_and_other_clinics_get_nothing(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $profile = "/clinics/50/branches/{$branch->id}/patients/{$patient}";
        $this->actingAs($staff)->post("{$profile}/contacts", $this->input());
        $id = (int) DB::table('patient_contacts')->value('id');

        [$registryOnly] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::UPDATE_PATIENTS], $branch->id);
        $this->actingAs($registryOnly);
        $this->get($profile)->assertOk()->assertInertia(fn (Assert $page) => $page->missing('patientContacts'))->assertDontSee('Zarmina');
        $this->post("{$profile}/contacts", $this->input(['contact_name' => 'Other']))->assertForbidden();

        [$reader] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA], $branch->id);
        $this->actingAs($reader);
        $this->get($profile)->assertInertia(fn (Assert $page) => $page->has('patientContacts.data', 1));
        $this->delete("{$profile}/contacts/{$id}")->assertForbidden();

        [$foreigner, $foreignBranch] = $this->staffAt(51);
        $this->actingAs($foreigner);
        $this->delete("{$profile}/contacts/{$id}")->assertForbidden();
        $this->delete("/clinics/51/branches/{$foreignBranch->id}/patients/{$patient}/contacts/{$id}")->assertNotFound();
        $this->assertDatabaseHas('patient_contacts', ['id' => $id, 'deleted_at' => null]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_replace([
            'contact_name' => 'Zarmina Example', 'relationship' => 'sibling', 'contact_type' => 'relative',
            'phone' => '+93 700 123 456',
        ], $overrides);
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
