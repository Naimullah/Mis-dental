<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PurchaseOrderPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_PURCHASE_ORDERS,
        'create' => Permission::CREATE_PURCHASE_ORDERS,
        'update' => Permission::UPDATE_PURCHASE_ORDERS,
        'approve' => Permission::APPROVE_PURCHASE_ORDERS,
        'cancel' => Permission::CANCEL_PURCHASE_ORDERS,
        'archive' => Permission::ARCHIVE_PURCHASE_ORDERS,
        'restore' => Permission::RESTORE_PURCHASE_ORDERS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $permissions = [];
        if ($clinic->status === ClinicStatus::Active && $branch->status === BranchStatus::Active
            && (int) $branch->clinic_id === (int) $clinic->id) {
            $permissions = $this->access->permissions($actor, $branch);
        }
        $view = in_array(Permission::VIEW_PURCHASE_ORDERS, $permissions, true);

        return array_map(fn (string $code): bool => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
