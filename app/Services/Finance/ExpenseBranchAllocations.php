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
     * @param  list<int>  $branches
     * @return list<int>
     */
    public function eligibleBranches(Expense $expense, array $branches): array
    {
        return array_values(DB::table('clinic_branches')->where('clinic_id', $expense->clinic_id)->whereIn('id', $branches)
            ->where('legal_entity_id', fn ($query) => $query->from('clinic_branches')->select('legal_entity_id')
                ->where('clinic_id', $expense->clinic_id)->where('id', $expense->branch_id))
            ->where('status', 'active')->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /** @return array<int, string> branch id => percentage */
    private function shares(Expense $expense): array
    {
        $shares = [];
        foreach (DB::table('expense_branch_allocations')->where('clinic_id', $expense->clinic_id)->where('expense_id', $expense->id)
            ->orderBy('branch_id')->get(['branch_id', DB::raw('CAST(share_percent AS TEXT) as share')]) as $row) {
            $shares[(int) $row->branch_id] = (string) BigDecimal::of($row->share)->toScale(5);
        }

        return $shares;
    }

    /**
     * Round the whole split on an authorized expense before hiding other branches.
     * Otherwise their rounding remainder would be reassigned to the viewer.
     *
     * @param  list<int>  $viewable
     * @return array{shares: list<array{branch_id: int, share_percent: string, amount: string}>, hidden: int}
     */
    public function visibleSplit(Expense $expense, array $viewable, int $scale): array
    {
        abort_unless(in_array($expense->branch_id, $viewable, true), 403);
        $split = $this->shares($expense);
        $amounts = PayrollShares::split($expense->amount, $scale, $split);
        $visible = [];
        foreach (array_intersect(array_keys($split), $viewable) as $branch) {
            $visible[] = [
                'branch_id' => $branch, 'share_percent' => rtrim(rtrim($split[$branch], '0'), '.'), 'amount' => $amounts[$branch],
            ];
        }

        return ['shares' => $visible, 'hidden' => count($split) - count($visible)];
    }

    /** A split is optional, but every existing share must still be eligible at approval. */
    public function approvable(Expense $expense): bool
    {
        $shares = $this->shares($expense);

        return $shares === [] || ($this->total($shares)->isEqualTo(100)
            && array_diff(array_keys($shares), $this->eligibleBranches($expense, array_keys($shares))) === []);
    }

    /** A split may only follow the expense to a branch of the same legal entity. */
    public function movable(Expense $expense, int $branchId): bool
    {
        $branches = array_keys($this->shares($expense));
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
        try {
            DB::transaction(function () use ($clinic, $expenseId, $new, $actor): void {
                $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
                $access = $this->policy->access($actor, $clinic);
                abort_if($access['allocation_create'] === [] && $access['allocation_update'] === [], 403);
                $expense = Expense::query()->where('clinic_id', $clinic->id)->whereIn('branch_id', $access['allocations'])
                    ->lockForUpdate()->findOrFail($expenseId);
                $rows = fn () => DB::table('expense_branch_allocations')->where('clinic_id', $clinic->id)->where('expense_id', $expense->id);
                $permitted = $access[$new === [] || $rows()->exists() ? 'allocation_update' : 'allocation_create'];
                abort_if(array_diff([$expense->branch_id, ...array_keys($new)], $permitted) !== []
                    || $rows()->whereNotIn('branch_id', $permitted)->exists(), 403);
                $old = $this->shares($expense);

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

                $rows()->whereIn('branch_id', $permitted)->delete();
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
        if (array_diff(array_keys($new), $this->eligibleBranches($expense, array_keys($new))) !== []) {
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
