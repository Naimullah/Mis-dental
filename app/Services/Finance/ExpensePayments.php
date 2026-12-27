<?php

namespace App\Services\Finance;

use App\Enums\ExpensePaymentStatus;
use App\Enums\ExpenseStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpensePayment;
use App\Models\Users\User;
use App\Policies\ExpensePaymentPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

/**
 * Writes for expense payments. Posting moves the account balance and sets the expense to partly
 * paid or paid; reversing undoes both. No journal entry is written until table 143.
 */
final class ExpensePayments
{
    public function __construct(
        private readonly ExpensePaymentPolicy $policy,
        private readonly AccountBalanceService $balances,
        private readonly AuditTrail $audit,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, int $expenseId, array $data): ExpensePayment
    {
        return $this->guarded($actor, $clinic, 'create', null, function () use ($actor, $clinic, $expenseId, $data): ExpensePayment {
            $expense = $this->expense($actor, $clinic, $expenseId, 'create');
            $key = (string) $data['idempotency_key'];
            $amount = $this->rounded($expense, (string) $data['amount']);
            $repeat = ExpensePayment::query()->where('clinic_id', $clinic->id)->where('idempotency_key', $key)->first();
            if ($repeat !== null) {
                // The same form sent twice: answer with what the first one made.
                if ($repeat->expense_id !== $expense->id || $repeat->financial_account_id !== (int) $data['financial_account_id']
                    || $repeat->amount !== (string) $amount || substr($repeat->paid_at, 0, 10) !== $data['paid_on']) {
                    $this->fail('idempotency_key', 'This form was already used. Start a new payment.');
                }

                return $repeat;
            }
            $this->assertRoom($expense, $amount);
            $this->assertAccount($clinic, $expense, (int) $data['financial_account_id']);

            $payment = new ExpensePayment;
            $payment->forceFill([
                'clinic_id' => $clinic->id, 'expense_id' => $expense->id, 'financial_account_id' => (int) $data['financial_account_id'],
                'amount' => (string) $amount, 'currency_code' => $expense->currency_code,
                'status' => ExpensePaymentStatus::Pending, 'paid_at' => $data['paid_on'].' 00:00:00', 'idempotency_key' => $key,
            ]);
            $this->persist($payment);
            $this->assertStored($payment, $amount);
            $this->record($actor, $payment, 'created', [
                'expense_id' => [null, (string) $expense->id], 'financial_account_id' => [null, (string) $payment->financial_account_id],
                'amount' => [null, (string) $amount], 'paid_on' => [null, (string) $data['paid_on']], 'status' => [null, 'pending'],
            ]);

            return $payment;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $expenseId, int $id, array $data): void
    {
        $this->guarded($actor, $clinic, 'update', $id, function () use ($actor, $clinic, $expenseId, $id, $data): null {
            $expense = $this->expense($actor, $clinic, $expenseId, 'update');
            $payment = $this->find($expense, $id, ExpensePaymentStatus::Pending, 'Only a pending payment can be changed.');
            $amount = $this->rounded($expense, (string) $data['amount']);
            $account = (int) $data['financial_account_id'];
            $changes = [];
            if ($account !== $payment->financial_account_id) {
                $this->assertAccount($clinic, $expense, $account);
                $changes['financial_account_id'] = [(string) $payment->financial_account_id, (string) $account];
            }
            if ((string) $amount !== $payment->amount) {
                $this->assertRoom($expense, $amount);
                $changes['amount'] = [$payment->amount, (string) $amount];
            }
            $old = substr($payment->paid_at, 0, 10);
            if ($old !== $data['paid_on']) {
                $changes['paid_on'] = [$old, (string) $data['paid_on']];
            }
            if ($changes !== []) {
                $payment->financial_account_id = $account;
                $payment->amount = (string) $amount;
                $payment->paid_at = $data['paid_on'].' 00:00:00';
                $this->persist($payment);
                $this->assertStored($payment, $amount);
                $this->record($actor, $payment, 'updated', $changes);
            }

            return null;
        });
    }

    public function cancel(User $actor, Clinic $clinic, int $expenseId, int $id, string $reason): void
    {
        $this->guarded($actor, $clinic, 'cancel', $id, function () use ($actor, $clinic, $expenseId, $id, $reason): null {
            $expense = $this->expense($actor, $clinic, $expenseId, 'reverse');
            $payment = $this->find($expense, $id, ExpensePaymentStatus::Pending, 'Only a pending payment can be cancelled.');
            $payment->status = ExpensePaymentStatus::Reversed;
            $this->persist($payment);
            $this->record($actor, $payment, 'cancelled', ['status' => ['pending', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    public function post(User $actor, Clinic $clinic, int $expenseId, int $id): void
    {
        $this->guarded($actor, $clinic, 'post', $id, function () use ($actor, $clinic, $expenseId, $id): null {
            $expense = $this->expense($actor, $clinic, $expenseId, 'post');
            $payment = $this->find($expense, $id, ExpensePaymentStatus::Pending, 'Only a pending payment can be posted.');
            $amount = BigDecimal::of($payment->amount);
            $this->assertRoom($expense, $amount);
            $account = $this->assertAccount($clinic, $expense, $payment->financial_account_id);
            $zone = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $expense->branch_id)->value('time_zone');
            if (substr($payment->paid_at, 0, 10) > now($zone ?: 'UTC')->toDateString()) {
                $this->fail('payment', 'A payment cannot be posted before its payment date.');
            }

            $payment->status = ExpensePaymentStatus::Posted;
            $this->persist($payment);
            $this->balances->adjust($clinic->id, $account->id, $amount->negated(), (bool) $account->allow_negative);
            $this->settle($actor, $expense, $payment);
            $this->record($actor, $payment, 'posted', ['status' => ['pending', 'posted']]);

            return null;
        });
    }

    public function reverse(User $actor, Clinic $clinic, int $expenseId, int $id, string $reason): void
    {
        $this->guarded($actor, $clinic, 'reverse', $id, function () use ($actor, $clinic, $expenseId, $id, $reason): null {
            $expense = $this->expense($actor, $clinic, $expenseId, 'reverse');
            $payment = $this->find($expense, $id, ExpensePaymentStatus::Posted, 'Only a posted payment can be reversed.');
            $payment->status = ExpensePaymentStatus::Reversed;
            $this->persist($payment);
            $this->balances->adjust($clinic->id, $payment->financial_account_id, BigDecimal::of($payment->amount), true);
            $this->settle($actor, $expense, $payment);
            $this->record($actor, $payment, 'reversed', ['status' => ['posted', 'reversed'], 'reason' => [null, $reason]]);

            return null;
        });
    }

    /** What the posted payments of an expense add up to. */
    public function paid(Expense $expense): BigDecimal
    {
        // SQLite SUM on decimal amounts can accumulate floating point error.
        $total = BigDecimal::zero()->toScale(4);
        $rows = DB::table('expense_payments')->where('clinic_id', $expense->clinic_id)->where('expense_id', $expense->id)
            ->where('status', 'posted')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
        foreach ($rows as $row) {
            $total = $total->plus($row->amount);
        }

        return $total;
    }

    /** @param 'create'|'update'|'post'|'reverse' $action */
    private function expense(User $actor, Clinic $clinic, int $id, string $action): Expense
    {
        return $this->policy->parentExpense($clinic, $id, $this->policy->access($actor, $clinic)[$action], true);
    }

    private function rounded(Expense $expense, string $input): BigDecimal
    {
        $units = DB::table('currencies')->where('code', $expense->currency_code)->value('minor_units');
        if ($units === null || (int) $units < 0 || (int) $units > 4) {
            $this->fail('amount', 'Choose an active currency.');
        }
        $amount = BigDecimal::of($input)->toScale((int) $units, RoundingMode::HalfUp);
        if (! $amount->isPositive()) {
            $this->fail('amount', 'Enter an amount greater than zero.');
        }

        return $amount->toScale(4);
    }

    private function assertRoom(Expense $expense, BigDecimal $amount): void
    {
        if (! in_array($expense->status, [ExpenseStatus::Approved, ExpenseStatus::PartlyPaid], true)) {
            $this->fail('payment', 'Only an approved expense with an unpaid balance can be paid.');
        }
        if ($this->paid($expense)->plus($amount)->isGreaterThan($expense->amount)) {
            $this->fail('amount', 'The amount is more than the unpaid balance.');
        }
    }

    /** An active account of the expense branch's legal entity, in its currency, open to that branch. */
    private function assertAccount(Clinic $clinic, Expense $expense, int $id): stdClass
    {
        $entity = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $expense->branch_id)->value('legal_entity_id');
        $account = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->where('id', $id)->where('legal_entity_id', $entity)
            ->where('currency_code', $expense->currency_code)->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $expense->branch_id))
            ->lockForUpdate()->first(['id', 'allow_negative']);
        if ($account === null) {
            $this->fail('financial_account_id', 'Choose an active account of the same legal entity and currency.');
        }

        return $account;
    }

    /** Sets the status that the posted payments prove; the database checks the same sum. */
    private function settle(User $actor, Expense $expense, ExpensePayment $payment): void
    {
        $paid = $this->paid($expense);
        $from = $expense->status;
        $to = match (true) {
            $paid->isZero() => ExpenseStatus::Approved,
            $paid->isLessThan($expense->amount) => ExpenseStatus::PartlyPaid,
            default => ExpenseStatus::Paid,
        };
        if ($to === $from) {
            return;
        }
        $expense->status = $to;
        if (! $expense->save()) {
            throw new RuntimeException('The expense write was cancelled.');
        }
        $log = $this->audit->record('clinic.expense_settlement_changed', 'expense', $expense->id, $actor, clinicId: $expense->clinic_id);
        $this->audit->recordChanges($log, ['status' => [$from->value, $to->value], 'payment_id' => [null, (string) $payment->id]]);
    }

    private function find(Expense $expense, int $id, ExpensePaymentStatus $status, string $refusal): ExpensePayment
    {
        $payment = ExpensePayment::query()->where('clinic_id', $expense->clinic_id)->where('expense_id', $expense->id)
            ->lockForUpdate()->findOrFail($id);
        if ($payment->status !== $status) {
            $this->fail('payment', $refusal);
        }

        return $payment;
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
            $this->audit->record('clinic.expense_payment_'.$event.'_refused', 'expense_payment', $id, $actor, 'failure', clinicId: $clinic->id);
            if ($exception instanceof QueryException) {
                throw ValidationException::withMessages(['payment' => __('The payment could not be saved.')]);
            }
            throw $exception;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function persist(ExpensePayment $payment): void
    {
        if (! $payment->save()) {
            throw new RuntimeException('The expense payment write was cancelled.');
        }
    }

    /** Refuse silent precision loss on SQLite's numeric storage. */
    private function assertStored(ExpensePayment $payment, BigDecimal $amount): void
    {
        if (ExpensePayment::query()->findOrFail($payment->id)->amount !== (string) $amount) {
            $this->fail('amount', 'This amount cannot be stored exactly.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, ExpensePayment $payment, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.expense_payment_'.$event, 'expense_payment', $payment->id, $actor, clinicId: $payment->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
