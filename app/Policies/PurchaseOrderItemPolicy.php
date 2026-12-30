<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\Schema;

final class PurchaseOrderItemPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_PURCHASE_ORDER_ITEMS,
        'create' => Permission::CREATE_PURCHASE_ORDER_ITEMS,
        'update' => Permission::UPDATE_PURCHASE_ORDER_ITEMS,
        'archive' => Permission::ARCHIVE_PURCHASE_ORDER_ITEMS,
        'restore' => Permission::RESTORE_PURCHASE_ORDER_ITEMS,
    ];

    public function __construct(private readonly PurchaseOrderPolicy $orders, private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $permissions = $this->orders->abilities($actor, $clinic, $branch)['view']
            ? $this->access->permissions($actor, $branch) : [];
        $view = in_array(Permission::VIEW_PURCHASE_ORDER_ITEMS, $permissions, true)
            && Schema::hasTable('purchase_order_items');

        return array_map(fn (string $code): bool => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
