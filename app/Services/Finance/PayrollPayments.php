<?php

namespace App\Services\Finance;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Payroll;
use App\Models\Finance\PayrollPayment;
use App\Models\Users\User;
use App\Policies\PayrollPaymentPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

/**
 * Each posting moves the account balance. Only the final installment settles
 * the payroll and linked commissions. Journal reconciliation is separate.
 * Audit records never name an amount.
 */
final class PayrollPayments
{
    public function __construct(
        private readonly PayrollPaymentPolicy $policy,
        private readonly AccountBalanceService $balances,
        private readonly PayrollCommissions $commissions,
        private readonly AuditTrail $audit,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): PayrollPayment
    {
        $this->policy->authorize($actor, $clinic, 'create');

        return $this->guarded($actor, $clinic, 'create', null, function () use ($actor, $clinic, $data): PayrollPayment {
            $payrollId = (int) $data['payroll_id'];
            $key = (string) $data['idempotency_key'];
            $requested = isset($data['installment_amount']) ? BigDecimal::of($data['installment_amount']) : null;
            $repeat = PayrollPayment::query()->where('clinic_id', $clinic->id)->where('idempotency_key', $key)->first();
            if ($repeat !== null) {
                // The same form sent twice: answer with what the first one made.
                if ($repeat->payroll_id !== $payrollId
                    || $repeat->financial_account_id !== (int) $data['financial_account_id']
                    || substr($repeat->paid_at, 0, 10) !== $data['paid_on']
                    || $repeat->amount_specified !== ($requested !== null)
                    || ($requested !== null && ! $requested->isEqualTo($this->amount($repeat)))) {
                    $this->fail('idempotency_key', 'This form was already used. Start a new payment.');
                }

                return $repeat;
            }
            $payroll = Payroll::query()->where('clinic_id', $clinic->id)->lockForUpdate()->find($payrollId);
            if ($payroll === null || $payroll->status !== PayrollStatus::Approved) {
                $this->fail('payroll_id', 'Choose an approved payroll of this clinic.');
            }
            if (PayrollPayment::query()->where('clinic_id', $clinic->id)->where('payroll_id', $payrollId)
                ->where('status', PayrollPaymentStatus::Pending->value)->exists()) {
                $this->fail('payroll_id', 'Post or cancel the pending installment first.');
            }
            $remaining = $this->remaining($payroll);
            if (! $remaining->isPositive()) {
                $this->fail('payroll_id', 'There is nothing to pay on this payroll.');
            }
            $amount = $requested ?? $remaining;
            if (! $amount->isPositive() || $amount->isGreaterThan($remaining) || $amount->getScale() > 4) {
                $this->fail('installment_amount', 'Enter a positive installment within the outstanding balance.');
            }
            $this->assertAccount($clinic, $payroll, (int) $data['financial_account_id']);

            $payment = new PayrollPayment;
            $payment->forceFill([
                'clinic_id' => $clinic->id, 'payroll_id' => $payrollId, 'financial_account_id' => (int) $data['financial_account_id'],
                'payment_no' => $this->nextNumber($clinic), 'amount' => (string) $amount, 'amount_specified' => $requested !== null, 'currency_code' => $payroll->currency_code,
                'status' => PayrollPaymentStatus::Pending, 'paid_at' => $data['paid_on'].' 00:00:00', 'idempotency_key' => $key,
            ]);
            $this->persist($payment);
            if (! $this->amount($payment)->isEqualTo($amount)) {
                $this->fail('installment_amount', 'This value cannot be stored accurately.');
            }
            $this->record($actor, $payment, 'created', [
                'payment_no' => [null, $payment->payment_no], 'payroll_id' => [null, (string) $payrollId],
                'financial_account_id' => [null, (string) $payment->financial_account_id],
                'paid_on' => [null, (string) $data['paid_on']], 'status' => [null, 'pending'],
            ]);

            return $payment;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        $this->guarded($actor, $clinic, 'update', $id, function () use ($actor, $clinic, $id, $data): null {
            $payment = $this->find($clinic, $id, PayrollPaymentStatus::Pending, 'Only a pending payment can be changed.');
            $account = (int) $data['financial_account_id'];
            $changes = [];
            if ($account !== $payment->financial_account_id) {
                $this->assertAccount($clinic, $this->payroll($clinic, $payment), $account);
                $changes['financial_account_id'] = [(string) $payment->financial_account_id, (string) $account];
            }
            $old = substr($payment->paid_at, 0, 10);
            if ($old !== $data['paid_on']) {
                $changes['paid_on'] = [$old, (string) $data['paid_on']];
            }
            if ($changes !== []) {
                $payment->financial_account_id = $account;
                $payment->paid_at = $data['paid_on'].' 00:00:00';
                $this->persist($payment);
                $this->record($actor, $payment, 'updated', $changes);
            }

            return null;
        });
    }

    public function cancel(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->policy->authorize($actor, $clinic, 'reverse');
        $this->guarded($actor, $clinic, 'cancel', $id, function () use ($actor, $clinic, $id, $reason): null {
            $payment = $this->find($clinic, $id, PayrollPaymentStatus::Pending, 'Only a pending payment can be cancelled.');
            $payment->status = PayrollPaymentStatus::Reversed;
            $this->persist($payment);
            $this->record($actor, $payment, 'cancelled', ['status' => ['pending', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    public function post(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'post');
        $this->guarded($actor, $clinic, 'post', $id, function () use ($actor, $clinic, $id): null {
            $payment = $this->find($clinic, $id, PayrollPaymentStatus::Pending, 'Only a pending payment can be posted.');
            $payroll = $this->payroll($clinic, $payment);
            if ($payroll->status !== PayrollStatus::Approved) {
                $this->fail('payment', 'Choose an approved payroll of this clinic.');
            }
            $account = $this->assertAccount($clinic, $payroll, $payment->financial_account_id);
            $zone = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->orderByDesc('is_main_branch')->orderBy('id')->value('time_zone');
            if (substr($payment->paid_at, 0, 10) > now($zone ?: 'UTC')->toDateString()) {
                $this->fail('payment', 'A payment cannot be posted before its payment date.');
            }
            if (! $this->commissions->payable($clinic, $payroll->id)) {
                $this->fail('payment', 'An open accounting period is required to pay the commissions on this payroll.');
            }

            $amount = $this->amount($payment);
            $remaining = $this->remaining($payroll)->minus($amount);
            if ($remaining->isNegative()) {
                $this->fail('payment', 'Enter a positive installment within the outstanding balance.');
            }
            $payment->status = PayrollPaymentStatus::Posted;
            $this->persist($payment);
            $this->balances->adjust($clinic->id, $account->id, $amount->negated(), (bool) $account->allow_negative);
            if ($remaining->isZero()) {
                $this->movePayroll($actor, $payroll, PayrollStatus::Paid, 'paid', $payment);
                $this->commissions->markPaid($actor, $clinic, $payroll->id, $payment->payment_no);
            }
            $this->record($actor, $payment, 'posted', ['status' => ['pending', 'posted']]);

            return null;
        });
    }

    public function reverse(User $actor, Clinic $clinic, int $id, string $reason, string $reference): void
    {
        $this->policy->authorize($actor, $clinic, 'reverse');
        $this->guarded($actor, $clinic, 'reverse', $id, function () use ($actor, $clinic, $id, $reason, $reference): null {
            $payment = $this->find($clinic, $id, PayrollPaymentStatus::Posted, 'Only a posted payment can be reversed.');
            $payroll = $this->payroll($clinic, $payment);
            if (! $this->commissions->returnable($clinic, $payroll->id)) {
                $this->fail('payment', 'An open accounting period is required to return the commissions on this payroll.');
            }

            $payment->status = PayrollPaymentStatus::Reversed;
            $this->persist($payment);
            $this->balances->adjust($clinic->id, $payment->financial_account_id, $this->amount($payment), true);
            // Commissions first: while the payroll is approved again only it may settle them.
            if ($payroll->status === PayrollStatus::Paid) {
                $this->commissions->markUnpaid($actor, $clinic, $payroll->id, $reference);
                $this->movePayroll($actor, $payroll, PayrollStatus::Approved, 'payment_reversed', $payment);
            }
            $this->record($actor, $payment, 'reversed', [
                'status' => ['posted', 'reversed'], 'reason' => [null, $reason], 'reference' => [null, $reference],
            ]);

            return null;
        });
    }

    private function find(Clinic $clinic, int $id, PayrollPaymentStatus $status, string $refusal): PayrollPayment
    {
        $payment = PayrollPayment::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        if ($payment->status !== $status) {
            $this->fail('payment', $refusal);
        }

        return $payment;
    }

    private function payroll(Clinic $clinic, PayrollPayment $payment): Payroll
    {
        return Payroll::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($payment->payroll_id);
    }

    /** An active account of the payroll period's legal entity, in the payroll's currency. */
    private function assertAccount(Clinic $clinic, Payroll $payroll, int $id): stdClass
    {
        $entity = DB::table('payroll_periods')->where('clinic_id', $clinic->id)->where('id', $payroll->period_id)->value('legal_entity_id');
        $account = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->where('id', $id)->where('legal_entity_id', $entity)
            ->where('currency_code', $payroll->currency_code)->where('is_active', true)->whereNull('deleted_at')->lockForUpdate()
            ->first(['id', 'allow_negative']);
        if ($account === null) {
            $this->fail('financial_account_id', 'Choose an active account of the same legal entity and currency.');
        }

        return $account;
    }

    private function remaining(Payroll $payroll): BigDecimal
    {
        $net = DB::table('payrolls')->where('clinic_id', $payroll->clinic_id)->where('id', $payroll->id)
            ->selectRaw('CAST(net_snapshot AS TEXT) AS net')->value('net');

        return BigDecimal::of((string) $net)->minus($this->postedTotals($payroll->clinic_id, [$payroll->id])[$payroll->id] ?? 0);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, BigDecimal>
     */
    public function postedTotals(int $clinicId, array $ids): array
    {
        $totals = [];
        $rows = DB::table('payroll_payments')->where('clinic_id', $clinicId)->whereIn('payroll_id', $ids)
            ->where('status', 'posted')->selectRaw('payroll_id, CAST(amount AS TEXT) AS paid')->cursor();
        foreach ($rows as $row) {
            $totals[$row->payroll_id] = ($totals[$row->payroll_id] ?? BigDecimal::zero())->plus($row->paid);
        }

        return $totals;
    }

    private function amount(PayrollPayment $payment): BigDecimal
    {
        return BigDecimal::of((string) DB::table('payroll_payments')->where('id', $payment->id)->selectRaw('CAST(amount AS TEXT) AS a')->value('a'));
    }

    private function movePayroll(User $actor, Payroll $payroll, PayrollStatus $to, string $event, PayrollPayment $payment): void
    {
        $from = $payroll->status;
        $payroll->status = $to;
        if (! $payroll->save()) {
            throw new RuntimeException('The payroll write was cancelled.');
        }
        $log = $this->audit->record('clinic.payroll_'.$event, 'payroll', $payroll->id, $actor, clinicId: $payroll->clinic_id);
        $this->audit->recordChanges($log, ['status' => [$from->value, $to->value], 'payment_no' => [null, $payment->payment_no]]);
    }

    /**
     * One locked transaction. A refusal is audited after the rollback so that the record is kept,
     * and database errors are replaced because they carry the bound amounts.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function guarded(User $actor, Clinic $clinic, string $event, ?int $id, callable $change): mixed
    {
        try {
            return DB::transaction(function () use ($clinic, $change): mixed {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();

                return $change();
            });
        } catch (ValidationException|QueryException $exception) {
            $this->audit->record('clinic.payroll_payment_'.$event.'_refused', 'payroll_payment', $id, $actor, 'failure', clinicId: $clinic->id);
            if ($exception instanceof QueryException) {
                throw ValidationException::withMessages(['payment' => __('The payment could not be saved.')]);
            }
            throw $exception;
        }
    }

    /** Numbers never repeat: rows are never deleted and the clinic is locked while one is taken. */
    private function nextNumber(Clinic $clinic): string
    {
        $last = PayrollPayment::query()->where('clinic_id', $clinic->id)->where('payment_no', 'like', 'PP-%')
            ->orderByRaw('length(payment_no) desc')->orderByDesc('payment_no')->value('payment_no');
        $number = $last === null ? 1 : (int) substr((string) $last, 3) + 1;

        return 'PP-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function persist(PayrollPayment $payment): void
    {
        if (! $payment->save()) {
            throw new RuntimeException('The payroll payment write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, PayrollPayment $payment, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.payroll_payment_'.$event, 'payroll_payment', $payment->id, $actor, clinicId: $payment->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
