<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LaboratoryPaymentPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_LABORATORY_PAYMENTS,
        'create' => Permission::CREATE_LABORATORY_PAYMENTS,
        'update' => Permission::UPDATE_LABORATORY_PAYMENTS,
        'post' => Permission::POST_LABORATORY_PAYMENTS,
        'reverse' => Permission::REVERSE_LABORATORY_PAYMENTS,
    ];

    public function __construct(private readonly LaboratoryInvoicePolicy $invoices, private readonly BranchMembershipAccess $branches) {}

    /** @return array<string,list<int>> Visible financial account IDs for each action. */
    public function accounts(User $actor, Clinic $clinic): array
    {
        $allowed = array_fill_keys(array_keys(self::ACTIONS), []);
        if (! Schema::hasTable('laboratory_payments') || ! $this->invoices->allows($actor, $clinic, 'view')) {
            return $allowed;
        }
        $accounts = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->get(['id', 'legal_entity_id', 'branch_id']);
        foreach (ClinicBranch::where('clinic_id', $clinic->id)->where('status', 'active')->get() as $branch) {
            $granted = $this->branches->permissions($actor, $branch);
            if (array_diff([Permission::VIEW_LABORATORY_INVOICES, Permission::VIEW_FINANCIAL_ACCOUNTS, Permission::VIEW_LABORATORY_PAYMENTS], $granted)) {
                continue;
            }
            foreach (self::ACTIONS as $action => $permission) {
                $extra = match ($action) {
                    'post' => [Permission::VIEW_CHART_OF_ACCOUNTS, Permission::VIEW_JOURNAL_ENTRIES, Permission::CREATE_JOURNAL_ENTRIES,
                        Permission::VIEW_JOURNAL_ENTRY_LINES, Permission::CREATE_JOURNAL_ENTRY_LINES, Permission::POST_JOURNAL_ENTRIES],
                    'reverse' => [Permission::VIEW_JOURNAL_ENTRIES, Permission::REVERSE_JOURNAL_ENTRIES],
                    default => [],
                };
                if (array_diff([$permission, ...$extra], $granted)) {
                    continue;
                }
                foreach ($accounts as $account) {
                    if ($account->legal_entity_id === $branch->legal_entity_id && ($account->branch_id === null || $account->branch_id === $branch->id)) {
                        $allowed[$action][$account->id] = (int) $account->id;
                    }
                }
            }
        }

        return array_map('array_values', $allowed);
    }
}
