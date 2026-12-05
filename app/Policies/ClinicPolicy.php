<?php

namespace App\Policies;

use App\Models\Clinic;
use App\Models\Permission;
use App\Models\User;

/** P05.01 clinic onboarding is platform administration; default is deny. */
class ClinicPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(Permission::VIEW_CLINICS);
    }

    public function create(User $actor): bool
    {
        return $actor->can(Permission::CREATE_CLINICS);
    }

    /** Covers editing details and the named status actions. */
    public function update(User $actor, Clinic $clinic): bool
    {
        return $actor->can(Permission::UPDATE_CLINICS);
    }
}
