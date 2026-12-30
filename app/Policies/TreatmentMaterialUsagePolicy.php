<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\Schema;

final class TreatmentMaterialUsagePolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_TREATMENT_MATERIAL_USAGES,
        'create' => Permission::CREATE_TREATMENT_MATERIAL_USAGES,
        'update' => Permission::UPDATE_TREATMENT_MATERIAL_USAGES,
        'post' => Permission::POST_TREATMENT_MATERIAL_USAGES,
        'reverse' => Permission::REVERSE_TREATMENT_MATERIAL_USAGES,
        'procedures' => Permission::VIEW_SESSION_PROCEDURES,
        'lots' => Permission::VIEW_INVENTORY_LOTS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $permissions = $this->access->permissions($actor, $branch);
        $view = ! array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS,
            Permission::VIEW_TREATMENT_MATERIAL_USAGES], $permissions)
            && $branch->status === BranchStatus::Active && $branch->clinic->status === ClinicStatus::Active
            && Schema::hasTable('treatment_material_usages');

        return array_map(fn (string $code) => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
