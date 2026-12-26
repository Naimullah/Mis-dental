<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class DoctorCommissionEntryPolicy
{
    public const ACTIONS = [
        'view' => Permission::VIEW_DOCTOR_COMMISSION_ENTRIES,
        'create' => Permission::CREATE_DOCTOR_COMMISSION_ENTRIES,
        'update' => Permission::UPDATE_DOCTOR_COMMISSION_ENTRIES,
        'approve' => Permission::APPROVE_DOCTOR_COMMISSION_ENTRIES,
        'pay' => Permission::PAY_DOCTOR_COMMISSION_ENTRIES,
        'reverse' => Permission::REVERSE_DOCTOR_COMMISSION_ENTRIES,
    ];

    public function __construct(private BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function authorize(User $actor, ClinicBranch $branch, string $action): array
    {
        $grants = $this->access->permissions($actor, $branch);
        $abilities = array_map(fn ($code) => in_array($code, $grants, true), self::ACTIONS);
        foreach (['approve', 'pay', 'reverse'] as $name) {
            $abilities[$name] = $abilities['update'] && $abilities[$name];
        }
        abort_unless($abilities['view'] && ($abilities[$action] ?? false), 403);

        return $abilities;
    }
}
