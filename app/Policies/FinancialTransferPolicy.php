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
 * A transfer touches two accounts and needs the permission for both: at the branch of a branch
 * account, and across the clinic for an account without a branch. Every action also needs view.
 * Default is deny.
 */
final class FinancialTransferPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_FINANCIAL_TRANSFERS,
        'create' => Permission::CREATE_FINANCIAL_TRANSFERS,
        'update' => Permission::UPDATE_FINANCIAL_TRANSFERS,
        'post' => Permission::POST_FINANCIAL_TRANSFERS,
        'reverse' => Permission::REVERSE_FINANCIAL_TRANSFERS,
    ];

    public function __construct(private readonly BranchMembershipAccess $branches, private readonly ClinicManagementAccess $clinics) {}

    /** @return array{branches: list<int>, whole: bool} where the actor may do this */
    public function scope(?User $actor, Clinic $clinic, string $action): array
    {
        if ($actor === null || ! isset(self::ACTIONS[$action]) || $actor->scope !== 'clinic' || $clinic->status !== ClinicStatus::Active) {
            return ['branches' => [], 'whole' => false];
        }
        $needed = array_values(array_unique([self::ACTIONS['view'], self::ACTIONS[$action]]));
        $branches = array_values(ClinicBranch::query()->where('clinic_id', $clinic->id)->orderBy('id')->get()
            ->filter(fn (ClinicBranch $branch): bool => array_diff($needed, $this->branches->permissions($actor, $branch)) === [])
            ->map(fn (ClinicBranch $branch): int => (int) $branch->id)->all());
        try {
            foreach ($needed as $permission) {
                $this->clinics->authorize($actor, $clinic, $permission);
            }
            $whole = true;
        } catch (HttpException) {
            $whole = false;
        }

        return ['branches' => $branches, 'whole' => $whole];
    }

    /** Whether the actor may do this somewhere in the clinic. */
    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        $scope = $this->scope($actor, $clinic, $action);

        return $scope['whole'] || $scope['branches'] !== [];
    }

    /**
     * @param  array{branches: list<int>, whole: bool}  $scope
     * @param  int|null  ...$accountBranches  the branch of each account, null for one without a branch
     */
    public function covers(array $scope, ?int ...$accountBranches): bool
    {
        foreach ($accountBranches as $branch) {
            if ($branch === null ? ! $scope['whole'] : ! in_array($branch, $scope['branches'], true)) {
                return false;
            }
        }

        return true;
    }
}
