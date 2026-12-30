<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/** Table 160: branch scoped. Every action also needs view; default deny. */
final class StockTransferPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_STOCK_TRANSFERS,
        'create' => Permission::CREATE_STOCK_TRANSFERS,
        'update' => Permission::UPDATE_STOCK_TRANSFERS,
        'approve' => Permission::APPROVE_STOCK_TRANSFERS,
        'cancel' => Permission::CANCEL_STOCK_TRANSFERS,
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
        $view = in_array(Permission::VIEW_STOCK_TRANSFERS, $permissions, true);

        return array_map(fn (string $code): bool => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
