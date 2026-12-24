<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for the teeth of invoice lines: seeing the invoice, its lines and line teeth, plus create to
 * add a tooth and update to remove one. Default is deny.
 */
final class InvoiceItemToothPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, bool $adds = false, bool $removes = false): void
    {
        $needed = [Permission::VIEW_INVOICES, Permission::VIEW_INVOICE_ITEMS, Permission::VIEW_INVOICE_ITEM_TEETH];
        if ($adds) {
            $needed[] = Permission::CREATE_INVOICE_ITEM_TEETH;
        }
        if ($removes) {
            $needed[] = Permission::UPDATE_INVOICE_ITEM_TEETH;
        }
        abort_if(array_diff($needed, $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $view = array_diff([Permission::VIEW_INVOICES, Permission::VIEW_INVOICE_ITEMS, Permission::VIEW_INVOICE_ITEM_TEETH], $granted) === [];

        return [
            'view' => $view,
            'create' => $view && in_array(Permission::CREATE_INVOICE_ITEM_TEETH, $granted, true),
            'update' => $view && in_array(Permission::UPDATE_INVOICE_ITEM_TEETH, $granted, true),
        ];
    }
}
