<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class InventoryLotPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_INVENTORY_LOTS,
        'create' => Permission::CREATE_INVENTORY_LOTS,
        'update' => Permission::UPDATE_INVENTORY_LOTS,
        'archive' => Permission::ARCHIVE_INVENTORY_LOTS,
        'restore' => Permission::RESTORE_INVENTORY_LOTS,
    ];

    public function __construct(private readonly BranchMembershipAccess $branches) {}

    /** @return array<string,list<int>> Branches where the same membership grants view and the action. */
    public function access(?User $actor, Clinic $clinic): array
    {
        $allowed = array_fill_keys(array_keys(self::ACTIONS), []);
        if ($actor?->scope !== 'clinic' || ! $actor->is_active || $clinic->status !== ClinicStatus::Active) {
            return $allowed;
        }
        $branches = ClinicBranch::where('clinic_id', $clinic->id)->where('status', BranchStatus::Active)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))->get();
        foreach ($branches as $branch) {
            $codes = $this->branches->permissions($actor, $branch);
            if (! in_array(self::ACTIONS['view'], $codes, true)) {
                continue;
            }
            foreach (self::ACTIONS as $action => $code) {
                if (in_array($code, $codes, true)) {
                    $allowed[$action][] = (int) $branch->id;
                }
            }
        }

        return $allowed;
    }

    /** @return list<int> */
    public function authorize(?User $actor, Clinic $clinic, string $action): array
    {
        $branches = $this->access($actor, $clinic)[$action] ?? [];
        abort_if($branches === [], 403);

        return $branches;
    }
}
