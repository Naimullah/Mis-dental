<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\Schema;

final class StockTransactionLinePolicy
{
    public function __construct(private readonly StockTransactionPolicy $headers, private readonly BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $headers = $this->headers->abilities($actor, $clinic, $branch);
        $codes = $headers['view'] && Schema::hasTable('stock_transaction_lines') ? $this->access->permissions($actor, $branch) : [];
        $view = in_array(Permission::VIEW_STOCK_TRANSACTION_LINES, $codes, true);

        return [
            'view' => $view,
            'create' => $view && in_array(Permission::CREATE_STOCK_TRANSACTION_LINES, $codes, true),
            'update' => $view && in_array(Permission::UPDATE_STOCK_TRANSACTION_LINES, $codes, true),
            'lots' => $view && in_array(Permission::VIEW_INVENTORY_LOTS, $codes, true),
            'post' => $view && $headers['post'],
            'reverse' => $view && $headers['reverse'],
        ];
    }
}
