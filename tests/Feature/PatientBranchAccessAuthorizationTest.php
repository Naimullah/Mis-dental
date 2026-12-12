<?php

namespace Tests\Feature;

use App\Models\ClinicBranch;
use App\Models\Patient;
use App\Models\PatientBranchAccess;
use App\Models\Permission;
use App\Models\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\PatientBranchAccessService;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PatientBranchAccessAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_production_management_gates_deny_existing_clinical_and_platform_roles(): void
    {
        $this->catalogs();
        [$patient, $home, $actor] = $this->context();
        [$foreignPatient, $foreign, $foreignActor] = $this->context(51);
        $grant = PatientBranchAccess::factory()->forContext($patient, $home, $actor)->create();
        $foreignGrant = PatientBranchAccess::factory()->forContext($foreignPatient, $foreign, $foreignActor)->create();
        $this->branchRole($actor, $home, 'clinic_admin');
        $this->clinicalPermission('clinic_admin', Permission::UPDATE_PATIENTS);
        $service = app(PatientBranchAccessService::class);
        $input = ['grant_basis' => 'manual_approval', 'purpose' => 'care', 'expires_at' => now('UTC')->addDay()->toDateTimeString()];
       $before = $grant->refresh()->getRawOriginal();

        $this->assertTrue(Gate::has(PatientBranchAccessService::GRANT));
               $grantPermissionCodes = [
            Permission::VIEW_PATIENT_BRANCH_ACCESS,
            Permission::GRANT_PATIENT_BRANCH_ACCESS,
            Permission::REVOKE_PATIENT_BRANCH_ACCESS,
        ];

        $grantPermissionIds = Permission::query()
            ->whereIn('code', $grantPermissionCodes)
            ->pluck('id');

        // All three approved permission definitions must exist.
        $this->assertCount(3, $grantPermissionIds);

        foreach ($grantPermissionCodes as $code) {
            $this->assertDatabaseHas('permissions', [
                'code' => $code,
                'sensitivity' => 'high',
                'deleted_at' => null,
            ]);
        }

        // Registration must not automatically assign permissions.
        $this->assertFalse(
            DB::table('role_permissions')
                ->whereIn('permission_id', $grantPermissionIds)
                ->exists()
        );
        $this->denied(fn () => $service->grant(50, $home->id, $patient->id, $home->id, $input));
        $this->actingAs($actor);
        foreach ([
            fn () => $service->retrieve(50, $home->id, $grant->id),
            fn () => $service->retrieve(50, $home->id, $foreignGrant->id),
            fn () => $service->retrieve(51, $foreign->id, $foreignGrant->id),
            fn () => $service->grant(50, $home->id, $patient->id, $home->id, $input),
            fn () => $service->grant(50, $home->id, $foreignPatient->id, $home->id, $input),
            fn () => $service->revoke(50, $home->id, $grant->id),
            fn () => $service->revoke(50, $home->id, $foreignGrant->id),
        ] as $attempt) {
            $this->denied($attempt);
        }
        foreach (['update', 'delete', 'forceDelete', 'restore'] as $ability) {
            $this->assertFalse(Gate::allows($ability, $grant));
        }
        $this->assertFalse(app(PatientBranchAccessPolicy::class)->regrant($actor, $home, $home, $patient->id));

        $platform = User::factory()->create(['scope' => 'platform']);
        $this->actingAs($platform);
        config(['role-permissions.owner_user_id' => $platform->id]);
        $this->denied(fn () => $service->retrieve(50, $home->id, $grant->id));
        $this->denied(fn () => $service->revoke(50, $home->id, $grant->id));
        $this->assertDatabaseCount('patient_branch_access', 2);
        $this->assertSame($before, $grant->refresh()->getRawOriginal());
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'patient_branch_access']);
    }

    public function test_reusable_clinical_decision_requires_real_branch_role_grant_and_settings(): void
    {
        $this->catalogs();
        [$patient, $home, $actor] = $this->context();
        $destination = $this->branch(50, 'DEST');
        $this->branchRole($actor, $home, 'dentist');
        $this->branchRole($actor, $destination, 'dentist');
        $this->actingAs($actor);
        $policy = app(PatientBranchAccessPolicy::class);
        $allows = fn (ClinicBranch $branch, string $code = Permission::VIEW_PATIENTS) => $policy->allowsGrantBasedClinicalAccess($actor, $branch, $patient->id, $code);
        $this->assertFalse($allows($home));
        $grant = PatientBranchAccess::factory()->forContext($patient, $home, $actor)->create();
        $this->assertFalse($allows($home));
        $link = $this->clinicalPermission('dentist', Permission::VIEW_PATIENTS);
        $this->assertTrue($allows($home));
        $this->assertFalse($allows($home, Permission::VIEW_SENSITIVE_PATIENT_DATA));
        PatientBranchAccess::factory()->forContext($patient, $destination, $actor)->create();
        $this->assertFalse($allows($destination), 'Cross-branch access must stay disabled even with a valid grant and privilege.');
        $this->assertFalse($allows($home, PatientBranchAccessPolicy::GRANT));

        DB::table('role_permissions')->where($link)->delete();
        $this->assertFalse($allows($home), 'The same authenticated actor must lose access without a new login.');
        DB::table('role_permissions')->insert($link);
        $this->assertTrue($allows($home));
        $grant->forceFill(['grant_status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now('UTC')])->saveOrFail();
        $this->assertFalse(app(PatientBranchAccessService::class)->hasActiveGrant(50, $patient->id, $home->id));
        $this->assertFalse($allows($home));
        $this->assertFalse($policy->regrant($actor, $home, $home, $patient->id));
        DB::table('patient_branch_access')->insert([
            'clinic_id' => 50, 'patient_id' => $patient->id, 'branch_id' => $home->id, 'grant_basis' => 'registration',
            'purpose' => 'registration', 'grant_status' => 'active', 'granted_by' => $actor->id,
            'granted_at' => '2020-01-01 00:00:00', 'expires_at' => '2020-01-02 00:00:00',
        ]);
        $this->assertFalse($allows($home));
    }

    public function test_identity_membership_and_branch_state_are_rechecked(): void
    {
        $this->catalogs();
        [$patient, $home, $actor] = $this->context();
        $unassigned = User::factory()->create(['scope' => 'clinic']);
        $this->branchRole($actor, $home, 'dentist');
        $this->clinicalPermission('dentist', Permission::VIEW_PATIENTS);
        PatientBranchAccess::factory()->forContext($patient, $home, $actor)->create();
        $policy = app(PatientBranchAccessPolicy::class);
        $allows = fn (User $user, ClinicBranch $branch) => $policy->allowsGrantBasedClinicalAccess($user, $branch, $patient->id, Permission::VIEW_PATIENTS);
        $this->assertFalse($allows($actor, $home));
        $this->actingAs($unassigned);
        $this->assertFalse($allows($unassigned, $home));
        $this->assertFalse($allows($actor, $home));
        $this->actingAs($actor);
        $this->assertTrue($allows($actor, $home));
        $sameIdWrongTenant = (clone $home)->forceFill(['clinic_id' => 51]);
        $this->assertFalse($allows($actor, $sameIdWrongTenant));

        DB::table('users')->where('id', $actor->id)->update(['is_active' => false]);
        $this->assertFalse($allows($actor, $home));
        DB::table('users')->where('id', $actor->id)->update(['is_active' => true]);
        $membership = DB::table('user_branch_memberships')->where('user_id', $actor->id);
        $membership->update(['status' => 'suspended']);
        $this->assertFalse($allows($actor, $home));
        $membership->update(['status' => 'active', 'ends_at' => now('UTC')->subHour()->toDateTimeString()]);
        $this->assertFalse($allows($actor, $home));
        $membership->update(['ends_at' => null]);
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->assertFalse($allows($actor, $home));
    }

    private function catalogs(): void
    {
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
    }

    /** @return array{Patient, ClinicBranch, User} */
    private function context(int $clinic = 50): array
    {
        $this->ensureClinic($clinic);
        DB::table('clinic_settings')->insert(['clinic_id' => $clinic, 'created_at' => now(), 'updated_at' => now()]);
        $branch = $this->branch($clinic, 'HOME');
        $user = User::factory()->create(['scope' => 'clinic']);

        return [Patient::factory()->registeredAt($branch, $user, 'PT-000001')->create(), $branch, $user];
    }

    private function branch(int $clinic, string $code): ClinicBranch
    {
        return ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'name' => 'Fixture '.$code, 'code' => $code,
        ]));
    }

    private function branchRole(User $user, ClinicBranch $branch, string $code): void
    {
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active',
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => DB::table('roles')->where('code', $code)->value('id'),
            'assigned_by' => User::factory()->create()->id,
        ]);
    }

    private function clinicalPermission(string $role, string $permission): array
    {
        $link = [
            'role_id' => DB::table('roles')->where('code', $role)->value('id'),
            'permission_id' => DB::table('permissions')->where('code', $permission)->value('id'),
        ];
        $this->assertNotNull($link['permission_id']);
        DB::table('role_permissions')->insert($link);

        return $link;
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            $this->fail('The production management operation should be denied.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        } catch (AuthorizationException $exception) {
            $this->assertFalse($exception->response()->allowed());
        }
    }
}
