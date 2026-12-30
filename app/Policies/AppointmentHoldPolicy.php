<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class AppointmentHoldPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return array<string, bool> */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $view = in_array(Permission::VIEW_APPOINTMENT_HOLDS, $granted, true);
        $update = $view && in_array(Permission::UPDATE_APPOINTMENT_HOLDS, $granted, true);

        return [
            'view' => $view,
            'create' => $view && in_array(Permission::CREATE_APPOINTMENT_HOLDS, $granted, true),
            'update' => $update,
            'convert' => $update && in_array(Permission::VIEW_APPOINTMENTS, $granted, true)
                && in_array(Permission::CREATE_APPOINTMENTS, $granted, true),
        ];
    }

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_unless($this->abilities($actor, $branch)[$action] ?? false, 403);
    }
}
