<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PatientToothEventPolicy
{
    private const VIEW = [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_TOOTH_EVENTS];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function view(User $actor, ClinicBranch $branch): bool
    {
        return ! array_diff(self::VIEW, $this->access->permissions($actor, $branch));
    }

    public function create(User $actor, ClinicBranch $branch): bool
    {
        return ! array_diff([...self::VIEW, P::CREATE_PATIENT_TOOTH_EVENTS], $this->access->permissions($actor, $branch));
    }
}
