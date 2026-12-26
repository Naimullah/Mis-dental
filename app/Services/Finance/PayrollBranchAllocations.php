<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Policies\PayrollBranchAllocationPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Writes for table 136. A payroll's split is saved as a whole, only while the payroll is a
 * draft. Audit records hold the percentages, never an amount.
 */
final class PayrollBranchAllocations
{
    public function __construct(private readonly PayrollBranchAllocationPolicy $policy, private readonly AuditTrail $audit) {}

    /**
     * Branches of the period's legal entity where the employee is assigned during the period.
     *
     * @return list<int>
     */
    public function eligibleBranches(Clinic $clinic, int $periodId, int $employeeId): array
    {
        $period = DB::table('payroll_periods')->where('clinic_id', $clinic->id)->where('id', $periodId)->first();
        if (! $period) {
            return [];
        }

        return array_values(DB::table('employee_branch_assignments as a')
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'a.clinic_id')->on('b.id', '=', 'a.branch_id'))
            ->where('a.clinic_id', $clinic->id)->where('a.employee_id', $employeeId)->where('a.status', '<>', 'cancelled')
            ->where('b.legal_entity_id', $period->legal_entity_id)->where('a.starts_on', '<=', $period->end_date)
            ->where(fn ($query) => $query->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $period->start_date))
            ->orderBy('a.branch_id')->distinct()->pluck('a.branch_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /** @param list<array{branch_id: int|string, share_percent: string}> $shares */
    public function save(User $actor, Clinic $clinic, int $payrollId, array $shares): void
    {
        $new = [];
        foreach ($shares as $share) {
            $new[(int) $share['branch_id']] = (string) BigDecimal::of($share['share_percent'])->toScale(5);
        }
        $this->write($actor, $clinic, $payrollId, $new);
    }

    public function clear(User $actor, Clinic $clinic, int $payrollId): void
    {
        $this->write($actor, $clinic, $payrollId, []);
    }

    /** @param array<int, string> $new branch id => percentage; empty clears the split */
    private function write(User $actor, Clinic $clinic, int $payrollId, array $new): void
    {
        // Refuse a user with no write ability at all before anything about the payroll is read.
        abort_unless($this->policy->allows($actor, $clinic, 'create') || $this->policy->allows($actor, $clinic, 'update'), 403);

        try {
            DB::transaction(function () use ($actor, $clinic, $payrollId, $new): void {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
                $payroll = DB::table('payrolls')->where('clinic_id', $clinic->id)->where('id', $payrollId)->lockForUpdate()->first();
                abort_unless($payroll instanceof stdClass, 404);
                $rows = fn () => DB::table('payroll_branch_allocations')->where('clinic_id', $clinic->id)->where('payroll_id', $payrollId);
                $old = [];
                foreach ($rows()->get(['branch_id', DB::raw('CAST(share_percent AS TEXT) as share')]) as $row) {
                    $old[(int) $row->branch_id] = (string) BigDecimal::of($row->share)->toScale(5);
                }
                $this->authorizeBranches($actor, $clinic, $old, $new);

                if ($payroll->status !== 'draft') {
                    $this->fail('allocation', 'Only a draft payroll can be allocated.');
                }
                if ($new !== []) {
                    $this->validateShares($clinic, $payroll, $new);
                }
                ksort($old);
                ksort($new);
                if ($old === $new) {
                    return;
                }

                $rows()->delete();
                foreach ($new as $branch => $share) {
                    DB::table('payroll_branch_allocations')->insert([
                        'clinic_id' => $clinic->id, 'payroll_id' => $payrollId, 'branch_id' => $branch, 'share_percent' => $share,
                    ]);
                }
                $event = $old === [] ? 'created' : ($new === [] ? 'cleared' : 'updated');
                $log = $this->audit->record('clinic.payroll_branch_allocation_'.$event, 'payroll', $payrollId, $actor, clinicId: $clinic->id);
                $changes = [];
                foreach (array_keys($old + $new) as $branch) {
                    $changes['branch_'.$branch] = [$old[$branch] ?? null, $new[$branch] ?? null];
                }
                $this->audit->recordChanges($log, $changes);
            });
        } catch (ValidationException $exception) {
            // Audited after the rollback so that the record is kept.
            $this->audit->record('clinic.payroll_branch_allocation_refused', 'payroll', $payrollId, $actor, 'failure', clinicId: $clinic->id);
            throw $exception;
        }
    }

    /**
     * A new split needs "create", a change needs "update", at every branch it names or named.
     * A branch that is not the clinic's is left to validation.
     *
     * @param  array<int, string>  $old
     * @param  array<int, string>  $new
     */
    private function authorizeBranches(User $actor, Clinic $clinic, array $old, array $new): void
    {
        $permitted = $this->policy->branchIds($actor, $clinic, $old === [] ? 'create' : 'update');
        abort_if($permitted === [], 403);
        $own = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', array_keys($old + $new))
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        abort_if(array_diff($own, $permitted) !== [], 403);
    }

    /** @param array<int, string> $new */
    private function validateShares(Clinic $clinic, stdClass $payroll, array $new): void
    {
        $eligible = $this->eligibleBranches($clinic, (int) $payroll->period_id, (int) $payroll->employee_id);
        if (array_diff(array_keys($new), $eligible) !== []) {
            $this->fail('shares', 'Choose only branches of this clinic where the employee is assigned in the period.');
        }
        $total = BigDecimal::zero();
        foreach ($new as $share) {
            if (! BigDecimal::of($share)->isPositive()) {
                $this->fail('shares', 'Each share must be greater than zero.');
            }
            $total = $total->plus($share);
        }
        if (! $total->isEqualTo(100)) {
            $this->fail('shares', 'The shares must total exactly 100.');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
