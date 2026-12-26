<?php

namespace App\Services\Finance;

use App\Enums\PayrollStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Payroll;
use App\Models\Users\User;
use App\Policies\PayrollPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

/**
 * Writes for payrolls. Audit records name the move, the reason and the reference, never an amount.
 * "Mark paid" moves no money; table 138 (payroll_payments) takes it over.
 */
final class Payrolls
{
    public function __construct(
        private readonly PayrollPolicy $policy,
        private readonly PayrollAmounts $amounts,
        private readonly PayrollCommissions $commissions,
        private readonly AuditTrail $audit,
    ) {}

    public function create(User $actor, Clinic $clinic, int $periodId, int $employeeId): Payroll
    {
        $this->policy->authorize($actor, $clinic, 'create');

        return $this->guarded(fn (): Payroll => DB::transaction(function () use ($actor, $clinic, $periodId, $employeeId): Payroll {
            $this->lock($clinic);
            $period = $this->processingPeriod($clinic, $periodId);
            $values = $this->amounts->calculate($clinic, $period, $employeeId);
            if (Payroll::query()->where(['clinic_id' => $clinic->id, 'period_id' => $periodId, 'employee_id' => $employeeId])
                ->where('status', '<>', PayrollStatus::Reversed->value)->exists()) {
                throw ValidationException::withMessages(['employee_id' => __('This employee already has a payroll for this period.')]);
            }
            $payroll = new Payroll;
            $payroll->forceFill($values + [
                'clinic_id' => $clinic->id, 'period_id' => $periodId, 'employee_id' => $employeeId,
                'status' => PayrollStatus::Draft, 'prepared_by' => $actor->id,
            ]);
            $this->persist($payroll);
            $this->record($actor, $payroll, 'created', [
                'period_id' => [null, (string) $periodId], 'employee_id' => [null, (string) $employeeId], 'status' => [null, 'draft'],
            ]);

            return $payroll;
        }));
    }

    /** Recalculating a draft reads the salary and lines again and makes the actor its preparer. */
    public function update(User $actor, Clinic $clinic, int $id): void
    {
        $this->write($actor, $clinic, $id, 'update', 'update', function (Payroll $payroll) use ($actor, $clinic): ?string {
            if ($payroll->status !== PayrollStatus::Draft) {
                return 'Only draft payrolls can be edited.';
            }
            $period = $this->processingPeriod($clinic, $payroll->period_id);
            $preparer = $payroll->prepared_by;
            $payroll->forceFill($this->amounts->calculate($clinic, $period, $payroll->employee_id, $payroll->id) + ['prepared_by' => $actor->id]);
            $this->persist($payroll);
            $this->record($actor, $payroll, 'updated', ['prepared_by' => [(string) $preparer, (string) $actor->id]]);

            return null;
        });
    }

    public function approve(User $actor, Clinic $clinic, int $id): void
    {
        $this->write($actor, $clinic, $id, 'approve', 'approve', function (Payroll $payroll) use ($actor, $clinic): ?string {
            if ($payroll->status !== PayrollStatus::Draft) {
                return 'That payroll state change is not allowed.';
            }
            if ($payroll->prepared_by === $actor->id && $this->anotherAdministrator($clinic, $actor)) {
                return 'Another administrator must approve a payroll you prepared.';
            }
            $period = $this->processingPeriod($clinic, $payroll->period_id);
            $current = $this->amounts->calculate($clinic, $period, $payroll->employee_id, $payroll->id);
            if ($current['gross_snapshot'] !== $payroll->gross_snapshot || $current['currency_code'] !== $payroll->currency_code) {
                return 'The salary structure has changed. Recalculate the draft before approving it.';
            }
            $payroll->forceFill(['status' => PayrollStatus::Approved, 'approved_by' => $actor->id, 'approved_at' => now()->utc()]);
            $this->persist($payroll);
            $this->record($actor, $payroll, 'approved', ['status' => ['draft', 'approved'], 'approved_by' => [null, (string) $actor->id]]);

            return null;
        });
    }

    public function pay(User $actor, Clinic $clinic, int $id, string $reference): void
    {
        $this->write($actor, $clinic, $id, 'pay', 'pay', function (Payroll $payroll) use ($actor, $clinic, $reference): ?string {
            if ($payroll->status !== PayrollStatus::Approved) {
                return 'Only an approved payroll can be marked paid.';
            }
            if (! $this->commissions->payable($clinic, $payroll->id)) {
                return 'An open accounting period is required to pay the commissions on this payroll.';
            }
            $payroll->status = PayrollStatus::Paid;
            $this->persist($payroll);
            $this->commissions->markPaid($actor, $clinic, $payroll->id, $reference);
            $this->record($actor, $payroll, 'paid', ['status' => ['approved', 'paid'], 'reference' => [null, $reference]]);

            return null;
        });
    }

    public function voidDraft(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->write($actor, $clinic, $id, 'reverse', 'void', function (Payroll $payroll) use ($actor, $reason): ?string {
            if ($payroll->status !== PayrollStatus::Draft) {
                return 'Only draft payrolls can be voided.';
            }
            $payroll->status = PayrollStatus::Reversed;
            $this->persist($payroll);
            $this->record($actor, $payroll, 'voided', ['status' => ['draft', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    public function reverse(User $actor, Clinic $clinic, int $id, string $reason, ?string $reference): void
    {
        $this->write($actor, $clinic, $id, 'reverse', 'reverse', function (Payroll $payroll) use ($actor, $reason, $reference): ?string {
            $from = $payroll->status;
            if ($from !== PayrollStatus::Approved && $from !== PayrollStatus::Paid) {
                return 'Only an approved or paid payroll can be reversed.';
            }
            if ($from === PayrollStatus::Paid && ($reference === null || $reference === '')) {
                throw ValidationException::withMessages(['reference' => __('Enter the reference for reversing a paid payroll.')]);
            }
            $payroll->status = PayrollStatus::Reversed;
            $this->persist($payroll);
            $this->record($actor, $payroll, 'reversed', [
                'status' => [$from->value, 'reversed'], 'reason' => [null, $reason], 'reference' => [null, $reference],
            ]);

            return null;
        });
    }

    /**
     * Runs one locked change to an existing row. The callback returns a message to refuse it;
     * the refusal is audited after the transaction so that the record is kept.
     *
     * @param  callable(Payroll): (string|null)  $change
     */
    private function write(User $actor, Clinic $clinic, int $id, string $ability, string $event, callable $change): void
    {
        $this->policy->authorize($actor, $clinic, $ability);
        $refusal = $this->guarded(fn (): ?string => DB::transaction(function () use ($clinic, $id, $change): ?string {
            $this->lock($clinic);

            return $change(Payroll::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id));
        }));
        if ($refusal !== null) {
            $this->audit->record('clinic.payroll_'.$event.'_refused', 'payroll', $id, $actor, 'failure', clinicId: $clinic->id);
            throw ValidationException::withMessages(['payroll' => __($refusal)]);
        }
    }

    /**
     * Database errors carry the bound amounts, so they are replaced before anything can log them.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (QueryException) {
            throw ValidationException::withMessages(['payroll' => __('The payroll change could not be saved.')]);
        }
    }

    private function lock(Clinic $clinic): void
    {
        DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
    }

    private function processingPeriod(Clinic $clinic, int $periodId): stdClass
    {
        $period = DB::table('payroll_periods')->where('clinic_id', $clinic->id)->where('id', $periodId)->whereNull('deleted_at')->lockForUpdate()->first();
        if (! $period || $period->status !== 'processing') {
            throw ValidationException::withMessages(['period_id' => __('Choose a payroll period of this clinic that is being processed.')]);
        }

        return $period;
    }

    private function anotherAdministrator(Clinic $clinic, User $actor): bool
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return DB::table('user_branch_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('clinic_branches as b', 'b.id', '=', 'm.branch_id')
            ->join('user_branch_roles as ur', 'ur.membership_id', '=', 'm.id')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('m.clinic_id', $clinic->id)->where('m.user_id', '<>', $actor->id)
            ->where('m.status', 'active')->where('m.starts_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('m.ends_at')->orWhere('m.ends_at', '>', $now))
            ->where('u.scope', 'clinic')->where('u.is_active', true)
            ->whereNotIn('b.status', ['suspended', 'closed'])
            ->where('r.scope', 'clinic')->where('r.code', 'clinic_admin')
            ->exists();
    }

    private function persist(Payroll $payroll): void
    {
        if (! $payroll->save()) {
            throw new RuntimeException('The payroll write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, Payroll $payroll, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.payroll_'.$event, 'payroll', $payroll->id, $actor, clinicId: $payroll->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
