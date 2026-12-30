<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\Schema;

final class GoodsReceiptPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_GOODS_RECEIPTS,
        'create' => Permission::CREATE_GOODS_RECEIPTS,
        'update' => Permission::UPDATE_GOODS_RECEIPTS,
        'post' => Permission::POST_GOODS_RECEIPTS,
        'reverse' => Permission::REVERSE_GOODS_RECEIPTS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $permissions = $clinic->status === ClinicStatus::Active && $branch->status === BranchStatus::Active
            && (int) $branch->clinic_id === (int) $clinic->id ? $this->access->permissions($actor, $branch) : [];
        $view = in_array(Permission::VIEW_GOODS_RECEIPTS, $permissions, true) && Schema::hasTable('goods_receipts');

        return array_map(fn (string $code) => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
