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

final class StockTransactionPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_STOCK_TRANSACTIONS,
        'create' => Permission::CREATE_STOCK_TRANSACTIONS,
        'update' => Permission::UPDATE_STOCK_TRANSACTIONS,
        'post' => Permission::POST_STOCK_TRANSACTIONS,
        'reverse' => Permission::REVERSE_STOCK_TRANSACTIONS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $permissions = $clinic->status === ClinicStatus::Active && $branch->status === BranchStatus::Active
            && (int) $branch->clinic_id === (int) $clinic->id ? $this->access->permissions($actor, $branch) : [];
        $view = in_array(Permission::VIEW_STOCK_TRANSACTIONS, $permissions, true) && Schema::hasTable('stock_transactions');

        return array_map(fn (string $code) => $view && in_array($code, $permissions, true), self::PERMISSIONS);
    }
}
