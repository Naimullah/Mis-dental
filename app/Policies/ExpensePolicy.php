<?php

namespace App\Policies;

use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class ExpensePolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_EXPENSES,
        'create' => Permission::CREATE_EXPENSES,
        'update' => Permission::UPDATE_EXPENSES,
        'approve' => Permission::APPROVE_EXPENSES,
        'void' => Permission::VOID_EXPENSES,
        'documents' => Permission::VIEW_EXPENSE_DOCUMENTS,
        'document_create' => Permission::CREATE_EXPENSE_DOCUMENTS,
        'document_update' => Permission::UPDATE_EXPENSE_DOCUMENTS,
        'payments' => Permission::VIEW_EXPENSE_PAYMENTS,
        'payment_create' => Permission::CREATE_EXPENSE_PAYMENTS,
        'payment_update' => Permission::UPDATE_EXPENSE_PAYMENTS,
        'payment_post' => Permission::POST_EXPENSE_PAYMENTS,
        'payment_reverse' => Permission::REVERSE_EXPENSE_PAYMENTS,
        'allocations' => Permission::VIEW_EXPENSE_BRANCH_ALLOCATIONS,
        'allocation_create' => Permission::CREATE_EXPENSE_BRANCH_ALLOCATIONS,
        'allocation_update' => Permission::UPDATE_EXPENSE_BRANCH_ALLOCATIONS,
    ];

    public function __construct(private readonly BranchMembershipAccess $branches) {}

    /** @return array<string,list<int>> */
    public function access(?User $actor, Clinic $clinic): array
    {
        $access = array_fill_keys(array_keys(self::PERMISSIONS), []);
        if ($actor?->scope !== 'clinic' || $clinic->status !== ClinicStatus::Active) {
            return $access;
        }
        $branches = ClinicBranch::query()->where('clinic_id', $clinic->id)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))->get();
        foreach ($branches as $branch) {
            $codes = $this->branches->permissions($actor, $branch);
            if (! in_array(Permission::VIEW_EXPENSES, $codes, true)) {
                continue;
            }
            foreach (self::PERMISSIONS as $action => $code) {
                if (in_array($code, $codes, true)) {
                    $access[$action][] = (int) $branch->id;
                }
            }
        }

        // Never allow a split to be rewritten through a branch hidden from the editor.
        foreach (['allocation_create', 'allocation_update'] as $action) {
            $access[$action] = array_values(array_intersect($access[$action], $access['allocations']));
        }

        return $access;
    }

    /** @param array<string,list<int>> $access
     * @return list<string>
     */
    public function actions(Expense $expense, array $access): array
    {
        if ($expense->journal_entry_id !== null) {
            return [];
        }

        return array_values(array_filter($expense->status->actions($expense->trashed()),
            fn (string $action): bool => in_array($expense->branch_id, $access[$this->permission($action)], true)));
    }

    /** @param list<int> $allowed */
    public function authorizeDestination(int $branch, array $allowed): void
    {
        abort_unless(in_array($branch, $allowed, true), 403);
    }

    public function permission(string $action): string
    {
        return match ($action) {
            'edit', 'archive', 'restore' => 'update',
            'reject' => 'approve',
            default => $action,
        };
    }
}
