<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class StockLocationPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, Clinic $clinic, ClinicBranch $branch, string $action): void
    {
        $permission = match ($action) {
            'view' => Permission::VIEW_STOCK_LOCATIONS,
            'create' => Permission::CREATE_STOCK_LOCATIONS,
            'update' => Permission::UPDATE_STOCK_LOCATIONS,
            default => abort(403),
        };
        abort_unless((int) $branch->clinic_id === (int) $clinic->id, 404);
        abort_unless(in_array($permission, $this->access->permissions($actor, $branch), true), 403);
    }
}
