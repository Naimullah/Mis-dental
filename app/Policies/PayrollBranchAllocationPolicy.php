<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Table 136: clinic administrators who may see payroll amounts, limited to the branches where
 * their membership holds the permission. Every action also needs view. Default is deny.
 */
final class PayrollBranchAllocationPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PAYROLL_BRANCH_ALLOCATIONS,
        'create' => Permission::CREATE_PAYROLL_BRANCH_ALLOCATIONS,
        'update' => Permission::UPDATE_PAYROLL_BRANCH_ALLOCATIONS,
    ];

    public function __construct(
        private readonly BranchMembershipAccess $branches,
        private readonly ClinicManagementAccess $clinics,
        private readonly PayrollPolicy $payrolls,
    ) {}

    /** @return list<int> the branches of the clinic where the actor may do this */
    public function branchIds(?User $actor, Clinic $clinic, string $action): array
    {
        if ($actor === null || ! isset(self::ACTIONS[$action]) || ! $this->payrolls->allows($actor, $clinic, 'view_sensitive')) {
            return [];
        }
        try {
            $this->clinics->authorize($actor, $clinic, self::ACTIONS['view']);
            $this->clinics->authorize($actor, $clinic, self::ACTIONS[$action]);
        } catch (HttpException) {
            return [];
        }
        $needed = [self::ACTIONS['view'], self::ACTIONS[$action]];

        return array_values(ClinicBranch::query()->where('clinic_id', $clinic->id)->orderBy('id')->get()
            ->filter(fn (ClinicBranch $branch): bool => array_diff($needed, $this->branches->permissions($actor, $branch)) === [])
            ->map(fn (ClinicBranch $branch): int => (int) $branch->id)->all());
    }

    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        return $this->branchIds($actor, $clinic, $action) !== [];
    }
}
