<?php

namespace Database\Seeders\Access;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\BranchMembershipService;
use App\Services\Clinics\BranchRoleAssignments;
use App\Services\Users\ClinicAccounts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Demo clinic logins use a shared configured password. Kabul has one login per staff role, and
 * the Herat clinic administrator's password is synchronized on each run.
 * Local/testing only. The shared password comes from SEED_DEMO_USERS_PASSWORD (never printed).
 * Existing Kabul role accounts with the same username are left alone.
 * Run with: php artisan db:seed --class="Database\Seeders\Access\DemoRoleUsersSeeder"
 */
class DemoRoleUsersSeeder extends Seeder
{
    /** role code => [username, name, email] */
    private const USERS = [
        'receptionist' => ['kabul_receptionist', 'Kabul Receptionist', 'kabul.receptionist@example.test'],
        'dentist' => ['kabul_dentist', 'Kabul Dentist', 'kabul.dentist@example.test'],
        'finance_cashier' => ['kabul_cashier', 'Kabul Cashier', 'kabul.cashier@example.test'],
        'hr_manager' => ['kabul_hr', 'Kabul HR Manager', 'kabul.hr@example.test'],
        'payroll_officer' => ['kabul_payroll', 'Kabul Payroll Officer', 'kabul.payroll@example.test'],
    ];

    private const HERAT_ADMIN = ['herat_admin', 'Herat Admin', 'herat.admin@example.test'];

    public function run(bool $preserveExisting = false): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo role users may only be seeded in local or testing environments.');
        }

        $password = config('admin-seeders.demo_users_password');
        if (! is_string($password) || trim($password) === '') {
            throw new RuntimeException('Configure SEED_DEMO_USERS_PASSWORD before seeding demo role users.');
        }

        DB::transaction(function () use ($password, $preserveExisting): void {
            $ownerId = config('role-permissions.owner_user_id');
            $actor = is_int($ownerId) ? User::query()->lockForUpdate()->find($ownerId) : null;
            if ($actor === null || $actor->scope !== 'platform' || ! $actor->is_active) {
                throw new RuntimeException('Configure ROLE_PERMISSION_OWNER_ID for an existing active platform owner.');
            }

            $clinic = Clinic::query()->where('code', 'DEMO-KABUL')->first();
            $branch = $clinic?->branches()->where('is_main_branch', true)->where('status', 'active')->first();
            if ($clinic === null || $branch === null) {
                throw new RuntimeException('DEMO-KABUL with an active main branch is required. Run DemoDataSeeder first.');
            }

            foreach (self::USERS as $roleCode => [$username, $name, $email]) {
                if ($preserveExisting && $this->alreadyProvisioned($username, $email, $branch, $roleCode)) {
                    continue;
                }
                if (User::query()->whereRaw('LOWER(username) = ?', [$username])->orWhereRaw('LOWER(email) = ?', [$email])->exists()) {
                    continue;
                }
                $role = Role::query()->system()->whereNull('clinic_id')->where(['code' => $roleCode, 'scope' => 'clinic'])->first();
                if ($role === null) {
                    throw new RuntimeException("System role {$roleCode} is missing. Run php artisan roles:sync --apply.");
                }

                $account = new User;
                app(ClinicAccounts::class)->save($actor, $account, [
                    'name' => $name, 'username' => $username, 'email' => $email, 'scope' => 'clinic',
                    'password' => $password, 'password_confirmation' => $password, 'locale_code' => 'en',
                ], verifyNewEmail: false);

                $membership = app(BranchMembershipService::class)->grant($actor, $clinic, $branch, [
                    'user_id' => $account->id,
                    'starts_at' => now()->setTimezone($branch->time_zone ?? 'UTC')->format(BranchMembershipService::LOCAL_FORMAT),
                    'is_primary' => true,
                ]);
                app(BranchRoleAssignments::class)->assign($actor, $clinic, $branch, $membership->id, $role->id);
            }

            $herat = Clinic::query()->where('code', 'DEMO-HERAT')->first();
            $heratBranch = $herat?->branches()->where('is_main_branch', true)->where('status', 'active')->first();
            if ($herat === null || $heratBranch === null) {
                throw new RuntimeException('DEMO-HERAT with an active main branch is required. Run DemoDataSeeder first.');
            }

            if (! $preserveExisting || ! $this->alreadyProvisioned(self::HERAT_ADMIN[0], self::HERAT_ADMIN[2], $heratBranch, 'clinic_admin')) {
                $this->seedHeratAdmin($actor, $herat, $heratBranch, $password);
            }
        }, attempts: 3);
    }

    private function alreadyProvisioned(string $username, string $email, ClinicBranch $branch, string $roleCode): bool
    {
        $accounts = User::query()->where(fn ($query) => $query
            ->whereRaw('LOWER(username) = ?', [$username])
            ->orWhereRaw('LOWER(email) = ?', [$email]))->lockForUpdate()->get();
        if ($accounts->isEmpty()) {
            return false;
        }

        $account = $accounts->first();
        $membership = app(BranchMembershipAccess::class)->effectiveMembershipId($account, $branch);
        if ($accounts->count() !== 1 || $account->username !== $username || strtolower($account->email) !== $email
            || ! $membership || ! DB::table('user_branch_roles as a')->join('roles as r', 'r.id', '=', 'a.role_id')
                ->where(['a.membership_id' => $membership, 'r.code' => $roleCode, 'r.scope' => 'clinic', 'r.is_system' => true])
                ->whereNull('r.clinic_id')->exists()) {
            throw new RuntimeException("Existing demo identity or branch role conflicts with $username.");
        }

        return true;
    }

    private function seedHeratAdmin(User $actor, Clinic $clinic, ClinicBranch $branch, string $password): void
    {
        [$username, $name, $email] = self::HERAT_ADMIN;
        $role = Role::query()->system()->whereNull('clinic_id')
            ->where(['code' => 'clinic_admin', 'scope' => 'clinic'])->first();
        if ($role === null) {
            throw new RuntimeException('System role clinic_admin is missing. Run php artisan roles:sync --apply.');
        }

        $matches = User::query()
            ->where(fn ($query) => $query
                ->whereRaw('LOWER(username) = ?', [$username])
                ->orWhereRaw('LOWER(email) = ?', [$email]))
            ->lockForUpdate()
            ->get();
        if ($matches->count() > 1) {
            throw new RuntimeException('Existing accounts conflict with the configured Herat administrator identity.');
        }

        $account = $matches->first();
        if ($account !== null) {
            if ($account->username !== $username || strtolower($account->email) !== $email || $account->scope !== 'clinic') {
                throw new RuntimeException('Existing account conflicts with the configured Herat administrator identity.');
            }

            app(ClinicAccounts::class)->save($actor, $account, [
                'name' => $account->name, 'username' => $username, 'email' => $email, 'scope' => 'clinic',
                'password' => $password, 'password_confirmation' => $password, 'locale_code' => $account->locale_code,
            ]);

            return;
        }

        $account = new User;
        app(ClinicAccounts::class)->save($actor, $account, [
            'name' => $name, 'username' => $username, 'email' => $email, 'scope' => 'clinic',
            'password' => $password, 'password_confirmation' => $password, 'locale_code' => 'en',
        ], verifyNewEmail: false);

        $membership = app(BranchMembershipService::class)->grant($actor, $clinic, $branch, [
            'user_id' => $account->id,
            'starts_at' => now()->setTimezone($branch->time_zone ?? 'UTC')->format(BranchMembershipService::LOCAL_FORMAT),
            'is_primary' => true,
        ]);
        app(BranchRoleAssignments::class)->assign($actor, $clinic, $branch, $membership->id, $role->id);
    }
}
