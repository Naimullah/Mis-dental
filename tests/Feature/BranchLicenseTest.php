<?php

namespace Tests\Feature;

use App\Models\Branches\BranchLicense;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BranchLicenseTest extends TestCase
{
    use RefreshDatabase;

    private int $branch;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
        $this->branch = $this->makeBranch(50, 'MAIN');
        $this->type = $this->makeType('facility', 'facility');
    }

    public function test_scoped_lifecycle_separates_verification_and_audits_changes(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $manager = $this->withPermission(Permission::MANAGE_BRANCH_LICENSES);
        $verifier = $this->withPermission(Permission::VERIFY_BRANCH_LICENSES);
        $url = "/platform/tenants/clinics/50/branches/{$this->branch}/licenses";
        $otherBranch = $this->makeBranch(50, 'SECOND');
        $input = [
            'license_type_id' => $this->type, 'license_number' => '00042',
            'issuing_authority' => 'Authority A', 'issued_on' => '2025-01-01', 'expires_on' => '2100-01-01',
        ];
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($manager)->from($url);
        $this->postJson($url, [...$input, 'branch_id' => $otherBranch])->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->postJson($url, [...$input, 'document_storage_key' => 'secret'])->assertUnprocessable()->assertJsonValidationErrors('document_storage_key');
        foreach ([
            $this->makeType('practitioner', 'practitioner'),
            $this->makeType('foreign', 'facility', 'PK'),
            $this->makeType('inactive', 'facility', 'AF', false),
        ] as $type) {
            $this->postJson($url, [...$input, 'license_type_id' => $type])->assertUnprocessable()->assertJsonValidationErrors('license_type_id');
        }
        $this->post($url, $input)->assertRedirect($url)->assertSessionHasNoErrors();
        $license = BranchLicense::sole();
        $this->assertSame('00042', $license->license_number);
        $item = $url.'/'.$license->id;
        $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('license_number');
        $this->post($url, [...$input, 'issuing_authority' => 'Authority B'])->assertSessionHasNoErrors();
        $this->patchJson($item.'/decision', ['verification_status' => 'verified'])->assertForbidden();

        unset($input['license_type_id']);
        $this->put($item, [...$input, 'issuing_authority' => 'Authority C'])->assertSessionHasNoErrors();
        $this->putJson("/platform/tenants/clinics/50/branches/{$otherBranch}/licenses/{$license->id}", $input)->assertNotFound();
        $this->get("/platform/tenants/clinics/51/branches/{$this->branch}/licenses")->assertNotFound();
        $this->get($url.'?q=Authority%20C&status=pending&type='.$this->type)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/branches/licenses/index')->where('canManage', true)->where('canVerify', false)
            ->has('licenses.data', 1)->where('licenses.data.0.issuing_authority', 'Authority C')
            ->missing('licenses.data.0.document_storage_key')->where('types.0.name', 'facility'));
        $this->actingAs($verifier)->putJson($item, $input)->assertForbidden();
        $this->patch($item.'/decision', ['verification_status' => 'verified'])->assertSessionHasNoErrors();
        $this->patchJson($item.'/decision', ['verification_status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('verification_status');
        $this->actingAs($manager)->putJson($item, $input)->assertUnprocessable()->assertJsonValidationErrors('verification_status');
        foreach (['created', 'updated', 'verified'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'branch.license_'.$event, 'entity_id' => (string) $license->id, 'clinic_id' => 50]);
        }
        $this->assertStringNotContainsString('00042', DB::table('audit_logs')->where('entity_type', 'branch_license')->get()->pluck('action')->toJson());
        $storageKey = DB::table('branch_licenses')->where('id', $license->id)->value('document_storage_key');
        $this->assertNotEmpty($storageKey);
        $this->assertStringNotContainsString($storageKey, DB::table('audit_logs')->get()->toJson());
        $this->delete($item)->assertSessionHasNoErrors();
        $this->assertSoftDeleted('branch_licenses', ['id' => $license->id]);
        $this->get($url.'?lifecycle=removed')->assertInertia(fn (Assert $page) => $page->has('licenses.data', 1));
        $this->post($item.'/restore')->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted('branch_licenses', ['id' => $license->id]);
        foreach (['removed', 'restored'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'branch.license_'.$event, 'entity_id' => (string) $license->id, 'clinic_id' => 50]);
        }
    }

    public function test_clinic_user_without_the_branch_is_denied(): void
    {
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($clinicUser)->get("/clinic/50/branches/{$this->branch}/licenses")->assertForbidden();
    }

    public function test_clinic_branch_license_permissions_are_limited_to_membership_branch(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => 50, 'code' => 'branch_license_manager', 'name' => 'Branch license manager',
            'scope' => 'clinic', 'is_system' => false,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('code', [Permission::VIEW_BRANCH_LICENSES_SCOPED, Permission::MANAGE_BRANCH_LICENSES_SCOPED])
            ->pluck('id', 'code');
        DB::table('role_permissions')->insert([
            ['role_id' => $roleId, 'permission_id' => $permissionIds[Permission::VIEW_BRANCH_LICENSES_SCOPED]],
            ['role_id' => $roleId, 'permission_id' => $permissionIds[Permission::MANAGE_BRANCH_LICENSES_SCOPED]],
        ]);
        $membershipId = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $clinicUser->id,
            'starts_at' => now()->subMinute(), 'ends_at' => null, 'status' => 'active', 'is_primary' => true, 'created_at' => now(),
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membershipId, 'role_id' => $roleId, 'assigned_by' => $clinicUser->id, 'assigned_at' => now(),
        ]);

        $path = "/clinic/50/branches/{$this->branch}/licenses";
        $this->actingAs($clinicUser)->get($path)->assertOk();
        $this->post($path, [
            'license_type_id' => $this->type, 'license_number' => 'CLINIC-01', 'issuing_authority' => 'Authority',
            'issued_on' => '2025-01-01',
        ])->assertRedirect($path)->assertSessionHasNoErrors();
        $otherBranch = $this->makeBranch(50, 'OTHER');
        $this->get("/clinic/50/branches/{$otherBranch}/licenses")->assertForbidden();
    }

    public function test_database_protects_scope_jurisdiction_and_verified_history(): void
    {
        $other = $this->makeBranch(50, 'SECOND');
        $data = ['clinic_id' => 50, 'branch_id' => $this->branch, 'license_type_id' => $this->type,
            'license_number' => 'DB-1', 'issuing_authority' => 'Authority', 'issued_on' => '2025-01-01', 'created_at' => now(),
            'document_storage_key' => 'branch-licenses/test/db-1'];
        $table = DB::table('branch_licenses');
        $id = $table->insertGetId($data);
        $row = DB::table('branch_licenses')->where('id', $id);
        $row->update(['verification_status' => 'verified']);
        foreach ([
            fn () => $table->insert([...$data, 'clinic_id' => 51]),
            fn () => $table->insert([...$data, 'verification_status' => 'verified', 'license_number' => 'DB-2']),
            fn () => $table->insert($data),
            fn () => (clone $row)->update(['branch_id' => $other]),
            fn () => (clone $row)->update(['issuing_authority' => 'Changed']),
            fn () => (clone $row)->delete(),
            fn () => DB::table('clinic_branches')->where('id', $this->branch)->update(['country_iso2' => 'PK']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected an invalid database write to fail.');
            } catch (QueryException) {
                $this->assertDatabaseHas('branch_licenses', ['id' => $id, 'branch_id' => $this->branch, 'verification_status' => 'verified']);
            }
        }
    }

    private function makeBranch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'country_iso2' => 'AF']);
    }

    private function makeType(string $code, string $scope, string $country = 'AF', bool $active = true): int
    {
        return DB::table('license_types')->insertGetId([
            'country_code' => $country, 'code' => $code, 'name' => $code, 'applies_to' => $scope, 'is_active' => $active,
        ]);
    }

    private function withPermission(string $ability): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'branch_license_'.$user->id, 'name' => 'Branch license role', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', $ability)->sole()->id]);

        return $user;
    }
}
