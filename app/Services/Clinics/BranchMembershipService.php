<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\MembershipStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * T04.01 grant, change, suspend, reactivate and revoke branch memberships. The clinic row is
 * locked first, so the overlap and primary checks cannot race. Nothing is ever deleted.
 * Times arrive as wall-clock text in the branch time zone (UTC while the branch has none).
 */
class BranchMembershipService
{
    public const LOCAL_FORMAT = 'Y-m-d\TH:i';

    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array{user_id: int|string, starts_at: string, ends_at?: string|null, is_primary: bool|int|string} $input */
    public function grant(User $actor, Clinic $clinic, ClinicBranch $branch, array $input): UserBranchMembership
    {
        return $this->grantWithScope($actor, $clinic, $branch, $input, false);
    }

    /** @param array{user_id: int|string, starts_at: string, ends_at?: string|null, is_primary: bool|int|string} $input */
    public function grantScoped(User $actor, Clinic $clinic, ClinicBranch $branch, array $input): UserBranchMembership
    {
        return $this->grantWithScope($actor, $clinic, $branch, $input, true);
    }

    /** @param array{user_id: int|string, starts_at: string, ends_at?: string|null, is_primary: bool|int|string} $input */
    private function grantWithScope(User $actor, Clinic $clinic, ClinicBranch $branch, array $input, bool $scoped): UserBranchMembership
    {
        return $this->write($actor, $clinic, $branch, function (Clinic $clinic, ClinicBranch $branch) use ($actor, $input): UserBranchMembership {
            $this->ensureOpen($clinic, $branch);
            $user = $this->member((int) $input['user_id']);

            $membership = new UserBranchMembership;
            $membership->clinic_id = $clinic->id;
            $membership->branch_id = $branch->id;
            $membership->user_id = $user->id;
            $membership->status = MembershipStatus::Active;
            $membership->starts_at = $this->toUtc($branch, $input['starts_at']);
            $membership->ends_at = $this->toUtc($branch, $input['ends_at'] ?? null);
            $membership->is_primary = (bool) $input['is_primary'];
            $this->ensureValid($membership);
            $this->persist($membership, $actor, 'granted');

            return $membership;
        }, $scoped);
    }

    /** @param array{ends_at?: string|null, is_primary: bool|int|string} $input */
    public function update(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $input): void
    {
        $this->updateWithScope($actor, $clinic, $branch, $id, $input, false);
    }

    /** @param array{ends_at?: string|null, is_primary: bool|int|string} $input */
    public function updateScoped(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $input): void
    {
        $this->updateWithScope($actor, $clinic, $branch, $id, $input, true);
    }

    /** @param array{ends_at?: string|null, is_primary: bool|int|string} $input */
    private function updateWithScope(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $input, bool $scoped): void
    {
        $this->write($actor, $clinic, $branch, function (Clinic $clinic, ClinicBranch $branch) use ($actor, $id, $input, $scoped): void {
            $this->ensureOpen($clinic, $branch);
            $membership = $this->locked($branch, $id);
            if ($membership->status === MembershipStatus::Revoked) {
                throw ValidationException::withMessages(['status' => __('A revoked membership cannot be changed.')]);
            }
            if ($scoped && array_key_exists('ends_at', $input) && filled($input['ends_at'])
                && app(ClinicManagementAccess::class)->isClinicAdministratorMembership($membership->id)
                && ! app(ClinicManagementAccess::class)->hasOtherActiveAdministrator($clinic, $membership->id)) {
                throw ValidationException::withMessages(['ends_at' => __('The last active clinic administrator membership cannot be ended.')]);
            }

            $membership->ends_at = $this->toUtc($branch, $input['ends_at'] ?? null);
            $membership->is_primary = (bool) $input['is_primary'];
            if (! $membership->isDirty()) {
                return;
            }
            $this->ensureValid($membership);
            $this->persist($membership, $actor, 'updated');
        }, $scoped);
    }

    /** Suspending and revoking only remove access, so they work even when the clinic or branch is closed. */
    public function changeStatus(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, MembershipStatus $next): void
    {
        $this->changeStatusWithScope($actor, $clinic, $branch, $id, $next, false);
    }

    public function changeStatusScoped(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, MembershipStatus $next): void
    {
        $this->changeStatusWithScope($actor, $clinic, $branch, $id, $next, true);
    }

    private function changeStatusWithScope(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, MembershipStatus $next, bool $scoped): void
    {
        $this->write($actor, $clinic, $branch, function (Clinic $clinic, ClinicBranch $branch) use ($actor, $id, $next, $scoped): void {
            $membership = $this->locked($branch, $id);
            if ($membership->status === $next) {
                return;
            }
            if (! $membership->status->canMoveTo($next)) {
                throw ValidationException::withMessages(['status' => __('A revoked membership cannot be changed.')]);
            }
            if ($scoped && $next !== MembershipStatus::Active
                && app(ClinicManagementAccess::class)->isClinicAdministratorMembership($membership->id)
                && ! app(ClinicManagementAccess::class)->hasOtherActiveAdministrator($clinic, $membership->id)) {
                throw ValidationException::withMessages(['status' => __('The last active clinic administrator membership cannot be suspended or revoked.')]);
            }
            if ($next === MembershipStatus::Active) {
                $this->ensureOpen($clinic, $branch);
                $this->member($membership->user_id);
            }

            $membership->status = $next;
            $this->persist($membership, $actor, match ($next) {
                MembershipStatus::Active => 'reactivated',
                MembershipStatus::Suspended => 'suspended',
                MembershipStatus::Revoked => 'revoked',
            });
        }, $scoped);
    }

    /**
     * @template T
     *
     * @param  callable(Clinic, ClinicBranch): T  $operation
     * @return T
     */
    private function write(User $actor, Clinic $clinic, ClinicBranch $branch, callable $operation, bool $scoped = false): mixed
    {
        if ($scoped) {
            app(ClinicManagementAccess::class)->authorize($actor, $clinic, Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED);
        } else {
            Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_MEMBERSHIPS);
        }

        return DB::transaction(function () use ($clinic, $branch, $operation): mixed {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $resolvedBranch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
            abort_unless($resolvedBranch instanceof ClinicBranch, 404);

            return $operation($clinic, $resolvedBranch);
        });
    }

    private function ensureOpen(Clinic $clinic, ClinicBranch $branch): void
    {
        if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic or branch cannot be changed.')]);
        }
    }

    private function member(int $userId): User
    {
        $user = User::query()->lockForUpdate()->find($userId);
        if ($user === null || $user->scope !== 'clinic' || ! $user->is_active) {
            throw ValidationException::withMessages(['user_id' => __('Choose an active clinic user.')]);
        }

        return $user;
    }

    private function locked(ClinicBranch $branch, int $id): UserBranchMembership
    {
        return $branch->memberships()->where('clinic_id', $branch->clinic_id)->lockForUpdate()->findOrFail($id);
    }

    private function toUtc(ClinicBranch $branch, ?string $local): ?CarbonImmutable
    {
        return blank($local) ? null
            : CarbonImmutable::createFromFormat('!'.self::LOCAL_FORMAT, $local, $branch->time_zone ?? 'UTC')->utc();
    }

    private function ensureValid(UserBranchMembership $membership): void
    {
        if ($membership->ends_at !== null && ! $membership->ends_at->greaterThan($membership->starts_at)) {
            throw ValidationException::withMessages(['ends_at' => __('The end must be later than the start.')]);
        }

        $others = UserBranchMembership::query()
            ->where('user_id', $membership->user_id)
            ->where('status', '<>', MembershipStatus::Revoked->value)
            ->when($membership->exists, fn ($query) => $query->where('id', '<>', $membership->id));

        $overlaps = (clone $others)->where('branch_id', $membership->branch_id)
            ->where(fn ($query) => $query->whereNull('ends_at')
                ->orWhere('ends_at', '>', UserBranchMembership::stamp($membership->starts_at)))
            ->when($membership->ends_at !== null,
                fn ($query) => $query->where('starts_at', '<', UserBranchMembership::stamp($membership->ends_at)))
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['starts_at' => __('This user already has a membership for this branch in that period.')]);
        }

        // One account belongs to one clinic, including its past memberships.
        if (UserBranchMembership::query()->where('user_id', $membership->user_id)->where('clinic_id', '<>', $membership->clinic_id)->exists()
            || Employee::query()->where('user_id', $membership->user_id)->where('clinic_id', '<>', $membership->clinic_id)->exists()) {
            throw ValidationException::withMessages(['user_id' => __('This user already belongs to another clinic.')]);
        }

        if ($membership->is_primary && (clone $others)->where('clinic_id', $membership->clinic_id)->where('is_primary', true)->exists()) {
            throw ValidationException::withMessages(['is_primary' => __('This user already has a primary branch in this clinic.')]);
        }
    }

    private function persist(UserBranchMembership $membership, User $actor, string $event): void
    {
        if (! $membership->save()) {
            throw new RuntimeException('The branch membership write was cancelled.');
        }

        $this->audit->record('branch.membership_'.$event, 'user_branch_membership', $membership->id, $actor,
            clinicId: $membership->clinic_id);
    }
}
