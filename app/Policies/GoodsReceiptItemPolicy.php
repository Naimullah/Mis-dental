<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\Schema;

final class GoodsReceiptItemPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_GOODS_RECEIPT_ITEMS,
        'create' => Permission::CREATE_GOODS_RECEIPT_ITEMS,
        'update' => Permission::UPDATE_GOODS_RECEIPT_ITEMS,
    ];

    public function __construct(private readonly GoodsReceiptPolicy $receipts, private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $permissions = $this->receipts->abilities($actor, $clinic, $branch)['view']
            ? $this->access->permissions($actor, $branch) : [];
        $view = in_array(Permission::VIEW_GOODS_RECEIPT_ITEMS, $permissions, true)
            && Schema::hasTable('goods_receipt_items');

        return array_map(fn (string $code): bool => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
