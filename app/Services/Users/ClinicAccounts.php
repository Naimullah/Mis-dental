<?php

namespace App\Services\Users;

use App\Models\Permission;

/** Clinic user accounts follow the platform account rules; only the scope and permission differ. */
class ClinicAccounts extends PlatformAccounts
{
    protected function scope(): string
    {
        return 'clinic';
    }

    protected function permission(): string
    {
        return Permission::MANAGE_CLINIC_USERS;
    }
}
