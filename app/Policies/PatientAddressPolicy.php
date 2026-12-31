<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Addresses are sensitive: reading needs patient view, sensitive patient data and address view at this branch;
 * creating and replacing or ending (manage) needs those and address manage. Default is deny.
 */
final class PatientAddressPolicy
{
    private const VIEW = [
        Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_ADDRESSES,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function viewAny(User $actor, ClinicBranch $branch): bool
    {
        return $this->abilities($this->access->permissions($actor, $branch))['view'];
    }

    public function create(User $actor, ClinicBranch $branch): bool
    {
        return $this->abilities($this->access->permissions($actor, $branch))['manage'];
    }

    public function update(User $actor, ClinicBranch $branch): bool
    {
        return $this->create($actor, $branch);
    }

    /**
     * @param  list<string>  $granted
     * @return array{view: bool, manage: bool}
     */
    public function abilities(array $granted): array
    {
        $view = ! array_diff(self::VIEW, $granted);

        return ['view' => $view, 'manage' => $view && in_array(Permission::MANAGE_PATIENT_ADDRESSES, $granted, true)];
    }
}
