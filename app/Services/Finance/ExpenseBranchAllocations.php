<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Users\User;
use App\Policies\ExpensePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes for table 142. An expense's split is saved as a whole, only while the expense is
 * recorded. Audit records hold the percentages, never an amount.
 */
final class ExpenseBranchAllocations
{
    public function __construct(private readonly ExpensePolicy $policy, private readonly AuditTrail $audit) {}

    /**
     * Active branches of the same legal entity as the given branch.
     *
     * @return list<int>
     */
    public function eligibleBranches(int $clinicId, int $branchId): array
    {
        $entity = DB::table('clinic_branches')->where('clinic_id', $clinicId)->where('id', $branchId)->value('legal_entity_id');

        return array_values(DB::table('clinic_branches')->where('clinic_id', $clinicId)->where('legal_entity_id', $entity)
            ->where('status', 'active')->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /** @return array<int, string> branch id => percentage */
    public function shares(int $clinicId, int $expenseId): array
    {
        $shares = [];
        foreach (DB::table('expense_branch_allocations')->where('clinic_id', $clinicId)->where('expense_id', $expenseId)
            ->orderBy('branch_id')->get(['branch_id', DB::raw('CAST(share_percent AS TEXT) as share')]) as $row) {
            $shares[(int) $row->branch_id] = (string) BigDecimal::of($row->share)->toScale(5);
        }

        return $shares;
    }

    /** May an expense of this branch with this split be approved? No split is allowed. */
    public function approvable(Expense $expense): bool
    {
        $shares = $this->shares($expense->clinic_id, $expense->id);

        return $shares === [] || ($this->total($shares)->isEqualTo(100)
            && array_diff(array_keys($shares), $this->eligibleBranches($expense->clinic_id, $expense->branch_id)) === []);
    }

    /** A split may only follow the expense to a branch of the same legal entity. */
    public function movable(Expense $expense, int $branchId): bool
    {
        $branches = array_keys($this->shares($expense->clinic_id, $expense->id));
        $entity = DB::table('clinic_branches')->where('clinic_id', $expense->clinic_id)->where('id', $branchId)->value('legal_entity_id');

        return $branches === [] || ! DB::table('clinic_branches')->where('clinic_id', $expense->clinic_id)->whereIn('id', $branches)
            ->where('legal_entity_id', '<>', $entity)->exists();
    }

    /** @param list<array{branch_id: int|string, share_percent: string}> $shares */
    public function save(User $actor, Clinic $clinic, int $expenseId, array $shares): void
    {
        $new = [];
        foreach ($shares as $share) {
            $new[(int) $share['branch_id']] = (string) BigDecimal::of($share['share_percent'])->toScale(5);
        }
        $this->write($actor, $clinic, $expenseId, $new);
    }

    public function clear(User $actor, Clinic $clinic, int $expenseId): void
    {
        $this->write($actor, $clinic, $expenseId, []);
    }

    /** @param array<int, string> $new branch id => percentage; empty clears the split */
    private function write(User $actor, Clinic $clinic, int $expenseId, array $new): void
    {
        // Refuse a user with no write ability at all before anything about the expense is read.
        $access = $this->policy->access($actor, $clinic);
        abort_if($access['allocation_create'] === [] && $access['allocation_update'] === [], 403);

        try {
            DB::transaction(function () use ($clinic, $expenseId, $new, $access, $actor): void {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
                $expense = Expense::query()->where('clinic_id', $clinic->id)->whereIn('branch_id', $access['allocations'])
                    ->lockForUpdate()->findOrFail($expenseId);
                $old = $this->shares($clinic->id, $expense->id);

                // A new split needs "create", a change needs "update", at the expense's branch and every branch named.
                // A branch that is no longer active gives nobody a permission: its share can only be removed.
                $permitted = $access[$old === [] ? 'allocation_create' : 'allocation_update'];
                $own = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', array_keys($old + $new))
                    ->where('status', 'active')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
                abort_if(array_diff([$expense->branch_id, ...$own], $permitted) !== [], 403);

                if ($expense->status->value !== 'recorded') {
                    $this->fail('allocation', 'Only a recorded expense can be split.');
                }
                if ($new !== []) {
                    $this->validateShares($expense, $new);
                }
                ksort($new);
                if ($old === $new) {
                    return;
                }

                $rows = fn () => DB::table('expense_branch_allocations')->where('clinic_id', $clinic->id)->where('expense_id', $expense->id);
                $rows()->delete();
                foreach ($new as $branch => $share) {
                    DB::table('expense_branch_allocations')->insert([
                        'clinic_id' => $clinic->id, 'expense_id' => $expense->id, 'branch_id' => $branch, 'share_percent' => $share,
                    ]);
                }
                $event = $old === [] ? 'created' : ($new === [] ? 'cleared' : 'updated');
                $log = $this->audit->record('clinic.expense_branch_allocation_'.$event, 'expense', $expense->id, $actor, clinicId: $clinic->id);
                $changes = [];
                foreach (array_keys($old + $new) as $branch) {
                    $changes['branch_'.$branch] = [$old[$branch] ?? null, $new[$branch] ?? null];
                }
                $this->audit->recordChanges($log, $changes);
            });
        } catch (ValidationException $exception) {
            // Audited after the rollback so that the record is kept.
            $this->audit->record('clinic.expense_branch_allocation_refused', 'expense', $expenseId, $actor, 'failure', clinicId: $clinic->id);
            throw $exception;
        }
    }

    /** @param array<int, string> $new */
    private function validateShares(Expense $expense, array $new): void
    {
        if (array_diff(array_keys($new), $this->eligibleBranches($expense->clinic_id, $expense->branch_id)) !== []) {
            $this->fail('shares', 'Choose only active branches of the same legal entity as the expense.');
        }
        foreach ($new as $share) {
            if (! BigDecimal::of($share)->isPositive()) {
                $this->fail('shares', 'Each share must be greater than zero.');
            }
        }
        if (! $this->total($new)->isEqualTo(100)) {
            $this->fail('shares', 'The shares must total exactly 100.');
        }
    }

    /** @param array<int, string> $shares */
    private function total(array $shares): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($shares as $share) {
            $total = $total->plus($share);
        }

        return $total;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
