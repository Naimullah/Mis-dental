<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for invoice lines: seeing the invoice and its lines, plus the action's own permission.
 * Update also covers removing a line from a draft. Default is deny.
 */
final class InvoiceItemPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_INVOICE_ITEMS,
        'create' => Permission::CREATE_INVOICE_ITEMS,
        'update' => Permission::UPDATE_INVOICE_ITEMS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_if(! isset(self::ACTIONS[$action]), 403);
        $needed = [Permission::VIEW_INVOICES, Permission::VIEW_INVOICE_ITEMS, self::ACTIONS[$action]];
        abort_if(array_diff($needed, $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /** @return array<string, bool> What the actor may do with lines at this branch. */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $view = in_array(Permission::VIEW_INVOICES, $granted, true) && in_array(Permission::VIEW_INVOICE_ITEMS, $granted, true);

        return [
            'view' => $view,
            'create' => $view && in_array(Permission::CREATE_INVOICE_ITEMS, $granted, true),
            'update' => $view && in_array(Permission::UPDATE_INVOICE_ITEMS, $granted, true),
        ];
    }
}
