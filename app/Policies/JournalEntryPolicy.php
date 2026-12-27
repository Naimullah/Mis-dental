<?php

namespace App\Policies;

use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A branch's entries need the permission at that branch. Entries without a branch are
 * for clinic administrators. Every action also needs view. Default is deny.
 */
final class JournalEntryPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_JOURNAL_ENTRIES,
        'create' => Permission::CREATE_JOURNAL_ENTRIES,
        'update' => Permission::UPDATE_JOURNAL_ENTRIES,
        'post' => Permission::POST_JOURNAL_ENTRIES,
        'reverse' => Permission::REVERSE_JOURNAL_ENTRIES,
    ];

    public function __construct(private readonly BranchMembershipAccess $branches, private readonly ClinicManagementAccess $clinics) {}

    /** @return list<int> the branches of the clinic where the actor may do this */
    public function branchIds(?User $actor, Clinic $clinic, string $action): array
    {
        if ($actor === null || ! isset(self::ACTIONS[$action]) || $actor->scope !== 'clinic' || $clinic->status !== ClinicStatus::Active) {
            return [];
        }
        $needed = [self::ACTIONS['view'], self::ACTIONS[$action]];

        return array_values(ClinicBranch::query()->where('clinic_id', $clinic->id)->orderBy('id')->get()
            ->filter(fn (ClinicBranch $branch): bool => array_diff($needed, $this->branches->permissions($actor, $branch)) === [])
            ->map(fn (ClinicBranch $branch): int => (int) $branch->id)->all());
    }

    public function wholeClinic(?User $actor, Clinic $clinic, string $action): bool
    {
        if ($actor === null || ! isset(self::ACTIONS[$action])) {
            return false;
        }
        try {
            $this->clinics->authorize($actor, $clinic, self::ACTIONS['view']);
            $this->clinics->authorize($actor, $clinic, self::ACTIONS[$action]);
        } catch (HttpException) {
            return false;
        }

        return true;
    }

    /** Whether the actor may do this somewhere in the clinic. */
    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        return $this->branchIds($actor, $clinic, $action) !== [] || $this->wholeClinic($actor, $clinic, $action);
    }

    /** @param int|null $branchId null for an entry without a branch */
    public function authorize(?User $actor, Clinic $clinic, ?int $branchId, string $action): void
    {
        abort_unless($branchId === null
            ? $this->wholeClinic($actor, $clinic, $action)
            : in_array($branchId, $this->branchIds($actor, $clinic, $action), true), 403);
    }
}
