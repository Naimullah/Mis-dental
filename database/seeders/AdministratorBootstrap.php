<?php

namespace Database\Seeders;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\BranchMembershipService;
use App\Services\Clinics\BranchRoleAssignments;
use App\Services\Clinics\BranchService;
use App\Services\Clinics\MainBranchCheck;
use App\Services\ClinicSubscriptionQuery;
use App\Services\UserRoles\UserRoleAssignments;
use App\Services\Users\ClinicAccounts;
use App\Services\Users\PlatformAccounts;
use App\Support\SafeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class AdministratorBootstrap
{
    /** @param 'platform_admin'|'clinic_admin'|'clinic_sub_admin' $code */
    public function run(string $code): bool
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Administrator seeders can only run in local or testing environments.');
        }

        [$name, $scope] = match ($code) {
            'platform_admin' => ['Platform Administrator', 'platform'],
            'clinic_admin' => ['Clinic Super Administrator', 'clinic'],
            'clinic_sub_admin' => ['Clinic Sub Administrator', 'clinic'],
        };
        $username = $code;
        $accountDefaults = [];
        if ($code === 'clinic_admin') {
            $name = (string) config('admin-seeders.clinic_admin.name', $name);
            $username = strtolower(SafeText::normalize((string) config('admin-seeders.clinic_admin.username', $code)));
            $accountDefaults = ['locale_code' => 'en'];
        }
        $email = strtolower(trim((string) config("admin-seeders.$code.email")));
        if ($email === '') {
            throw new RuntimeException("Configure the seed email for $code.");
        }

        return DB::transaction(function () use ($code, $name, $username, $scope, $email, $accountDefaults): bool {
            $ownerId = config('role-permissions.owner_user_id');
            $actor = is_int($ownerId) ? User::query()->lockForUpdate()->find($ownerId) : null;
            if ($actor === null || $actor->scope !== 'platform' || ! $actor->is_active) {
                throw new RuntimeException('Configure ROLE_PERMISSION_OWNER_ID for an existing active platform owner.');
            }

            $gate = Gate::forUser($actor);
            if ($scope === 'platform') {
                $gate->authorize(Permission::MANAGE_USERS);
                $gate->authorize(Permission::MANAGE_USER_ROLES);
            } else {
                $gate->authorize(Permission::MANAGE_CLINIC_USERS);
                $gate->authorize(Permission::MANAGE_BRANCH_MEMBERSHIPS);
                $gate->authorize(Permission::MANAGE_BRANCH_ROLES);
            }

            $role = Role::query()->system()->whereNull('clinic_id')
                ->where(['code' => $code, 'scope' => $scope])->lockForUpdate()->first();
            if ($role === null) {
                throw new RuntimeException("System role $code is missing. Run php artisan roles:sync --apply.");
            }

            [$clinic, $branch] = $scope === 'clinic' ? $this->clinicBranch($code) : [null, null];
            $accounts = User::query()->where(fn ($query) => $query
                ->whereRaw('LOWER(username) = ?', [$username])->orWhereRaw('LOWER(email) = ?', [$email]))
                ->lockForUpdate()->get();

            if ($accounts->isNotEmpty()) {
                $account = $accounts->first();
                if ($accounts->count() !== 1 || $account->is($actor) || $account->username !== $username
                    || strtolower($account->email) !== $email || $account->scope !== $scope || ! $account->is_active) {
                    throw new RuntimeException("Existing account conflicts with the configured identity for $code.");
                }

                $this->verifyAccess($account, $role, $branch);

                return false;
            }

            $password = config("admin-seeders.$code.password");
            if (! is_string($password) || trim($password) === '') {
                throw new RuntimeException("Configure a password before creating $code.");
            }

            $account = new User;
            app($scope === 'platform' ? PlatformAccounts::class : ClinicAccounts::class)
                ->save($actor, $account, [
                    'name' => $name,
                    'username' => $username,
                    'email' => $email,
                    'scope' => $scope,
                    'password' => $password,
                    'password_confirmation' => $password,
                    ...$accountDefaults,
                ], verifyNewEmail: false);

            if ($branch === null) {
                app(UserRoleAssignments::class)->grant($actor, ['user_id' => $account->id, 'role_id' => $role->id]);
            } else {
                $membership = app(BranchMembershipService::class)->grant($actor, $clinic, $branch, [
                    'user_id' => $account->id,
                    'starts_at' => now()->setTimezone($branch->time_zone ?? 'UTC')->format(BranchMembershipService::LOCAL_FORMAT),
                    'is_primary' => true,
                ]);
                app(BranchRoleAssignments::class)->assign($actor, $clinic, $branch, $membership->id, $role->id);
            }

            $this->verifyAccess($account, $role, $branch);

            return true;
        }, attempts: 3);
    }

    /** @return array{Clinic, ClinicBranch} */
    private function clinicBranch(string $code): array
    {
        $clinicCode = strtoupper(trim((string) config('admin-seeders.clinic_code')));
        $branchCode = strtoupper(trim((string) config('admin-seeders.branch_code')));
        $useMainBranch = $code === 'clinic_admin';
        if ($clinicCode === '' || (! $useMainBranch && $branchCode === '')) {
            throw new RuntimeException('Configure the seed clinic code and, for the sub administrator, the branch code.');
        }

        $clinic = Clinic::query()->where('code', $clinicCode)->lockForUpdate()->first();
        if ($clinic === null) {
            throw new RuntimeException("The configured seed clinic must exist. No clinic was found for $clinicCode.");
        }
        if ($clinic->status !== ClinicStatus::Active) {
            throw new RuntimeException("The configured seed clinic must exist and be active. $clinicCode is {$clinic->status->value}. For a draft clinic, register and link its legal entity, activate its main branch, then activate the clinic.");
        }

        $at = now();
        $coverage = app(ClinicSubscriptionQuery::class)->coverage($clinic, $at);
        if (! in_array($coverage?->stateAt($at), ['current', 'grace'], true)) {
            throw new RuntimeException('The configured seed clinic must have current subscription coverage.');
        }

        $branches = $clinic->branches()->where('status', BranchStatus::Active->value);
        $branch = ($useMainBranch ? $branches->where('is_main_branch', true) : $branches->where('code', $branchCode))
            ->lockForUpdate()->first();
        if (! $branch instanceof ClinicBranch || ($useMainBranch && ! app(MainBranchCheck::class)->hasActiveMainBranch($clinic))) {
            throw new RuntimeException('The configured seed branch must exist and be active. A clinic administrator requires an approved main branch.');
        }
        if ($useMainBranch) {
            app(BranchService::class)->ensureActivationPrerequisites($clinic, $branch);
        }

        return [$clinic, $branch];
    }

    private function verifyAccess(User $account, Role $role, ?ClinicBranch $branch): void
    {
        $platformRoles = $account->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all();
        $memberships = UserBranchMembership::query()->where('user_id', $account->id)->lockForUpdate()->get();

        if ($branch === null) {
            $matches = $platformRoles === [$role->id] && $memberships->isEmpty()
                && ! Employee::query()->where('user_id', $account->id)->exists();
        } else {
            $membership = $memberships->first();
            $matches = $platformRoles === [] && $memberships->count() === 1
                && $membership->is_primary && $membership->ends_at === null
                && app(BranchMembershipAccess::class)->effectiveMembershipId($account, $branch) === $membership->id
                && ! Employee::query()->where('user_id', $account->id)->where('clinic_id', '<>', $branch->clinic_id)->exists()
                && DB::table('user_branch_roles')->where('membership_id', $membership->id)
                    ->pluck('role_id')->map(fn ($id) => (int) $id)->all() === [$role->id];
        }

        if (! $matches) {
            throw new RuntimeException("Existing access conflicts with the configured membership or role for {$role->code}.");
        }
    }
}
