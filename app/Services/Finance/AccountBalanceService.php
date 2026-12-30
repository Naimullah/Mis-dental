<?php

namespace App\Services\Finance;

use App\Enums\PatientPaymentStatus as Status;
use App\Models\Finance\PatientPayment;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

final class AccountBalanceService
{
    public function __construct(private AuditTrail $audit) {}

    /**
     * @internal PatientPaymentService owns authorization, state checks, transaction and signed audit.
     * Save the state change and apply its delta together so a replay cannot apply it twice.
     */
    public function saveTransition(PatientPayment $payment): void
    {
        if (DB::transactionLevel() === 0 || ! $payment->exists || ! in_array($payment->status, [Status::Posted, Status::Reversed], true)) {
            throw new LogicException('A payment transition requires an existing payment and transaction.');
        }

        $key = ['clinic_id' => $payment->clinic_id, 'financial_account_id' => $payment->financial_account_id];
        $source = DB::table('patient_payments')->where($key)->where('id', $payment->id)
            ->lockForUpdate()->selectRaw('status, CAST(amount AS TEXT) AS amount')->firstOrFail();
        if ($source->status === $payment->status->value) {
            return;
        }

        $posting = $payment->status === Status::Posted;
        $expected = $posting ? Status::Pending : Status::Posted;
        if ($source->status !== $expected->value || ! $payment->isDirty('status')) {
            throw ValidationException::withMessages(['payment' => __('Invalid payment or unavailable selection.')]);
        }

        $query = DB::table('account_balances')->where($key);
        $current = $this->stored($query);
        if ($current === null) {
            if (! $posting || DB::table('patient_payments')->where($key)->whereIn('status', ['posted', 'reversed'])->exists()) {
                throw ValidationException::withMessages(['payment' => __('Invalid payment or unavailable selection.')]);
            }
        }

        $base = $current ?? BigDecimal::zero();
        $next = $posting ? $base->plus($source->amount) : $base->minus($source->amount);
        $this->checkPrecision($next);
        if (! $payment->saveOrFail()) {
            throw new LogicException('Payment transition was cancelled.');
        }
        $values = ['balance' => (string) $next, 'updated_at' => now()->utc()];
        if ($current === null) {
            DB::table('account_balances')->insert($key + $values);
        } else {
            $query->update($values);
        }
    }

    /**
     * @internal PayrollPayments owns authorization, state checks, the transaction and the audit.
     * Adds a signed amount; an account without a balance yet starts at zero.
     */
    public function adjust(int $clinicId, int $accountId, BigDecimal $delta, bool $allowNegative, string $refusal = 'The account balance is too low for this payment.'): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A balance change requires a transaction.');
        }
        $key = ['clinic_id' => $clinicId, 'financial_account_id' => $accountId];
        $current = $this->stored(DB::table('account_balances')->where($key));
        $next = ($current ?? BigDecimal::zero())->plus($delta);
        if (! $allowNegative && $next->isNegative()) {
            throw ValidationException::withMessages(['payment' => __($refusal)]);
        }
        $this->checkPrecision($next);
        $values = ['balance' => (string) $next, 'updated_at' => now()->utc()];
        if ($current === null) {
            DB::table('account_balances')->insert($key + $values);
        } else {
            DB::table('account_balances')->where($key)->update($values);
        }
    }

    /**
     * Restore a missing snapshot or verify an existing one. An opening amount outside
     * payment history cannot be distinguished from corruption without owner review.
     */
    public function rebuild(int $clinicId, int $accountId): string
    {
        return DB::transaction(function () use ($clinicId, $accountId): string {
            DB::table('financial_accounts')->where('clinic_id', $clinicId)->where('id', $accountId)
                ->lockForUpdate()->firstOrFail(['id']);
            $key = ['clinic_id' => $clinicId, 'financial_account_id' => $accountId];
            $current = $this->stored(DB::table('account_balances')->where($key));

            // SQLite SUM on decimal amounts can accumulate floating point error.
            $total = BigDecimal::zero()->toScale(4);
            $posted = DB::table('patient_payments')->where($key)->where('status', Status::Posted->value)
                ->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
            foreach ($posted as $payment) {
                $total = $total->plus($payment->amount);
            }
            if (Schema::hasTable('payroll_payments')) {
                $paid = DB::table('payroll_payments')->where($key)->where('status', 'posted')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
                foreach ($paid as $payment) {
                    $total = $total->minus($payment->amount);
                }
            }
            if (Schema::hasTable('laboratory_payments')) {
                $laboratory = DB::table('laboratory_payments')->where($key)->where('status', 'posted')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
                foreach ($laboratory as $payment) {
                    $total = $total->minus($payment->amount);
                }
            }
            if (Schema::hasTable('supplier_payments')) {
                $supplied = DB::table('supplier_payments')->where($key)->where('status', 'posted')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
                foreach ($supplied as $payment) {
                    $total = $total->minus($payment->amount);
                }
            }
            if (Schema::hasTable('expense_payments')) {
                $spent = DB::table('expense_payments')->where($key)->where('status', 'posted')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
                foreach ($spent as $payment) {
                    $total = $total->minus($payment->amount);
                }
            }
            if (Schema::hasTable('patient_refunds')) {
                $refunded = DB::table('patient_refunds')->where($key)->where('status', 'paid')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor();
                foreach ($refunded as $refund) {
                    $total = $total->minus($refund->amount);
                }
            }
            if (Schema::hasTable('financial_transfers')) {
                $posted = fn (string $side): Builder => DB::table('financial_transfers')->where('clinic_id', $clinicId)
                    ->where($side.'_account_id', $accountId)->where('status', 'posted')->selectRaw($side === 'from' ? 'CAST(from_amount AS TEXT) AS amount' : 'CAST(to_amount AS TEXT) AS amount');
                foreach ($posted('from')->cursor() as $transfer) {
                    $total = $total->minus($transfer->amount);
                }
                foreach ($posted('to')->cursor() as $transfer) {
                    $total = $total->plus($transfer->amount);
                }
            }
            $this->checkPrecision($total);

            if ($current === null) {
                DB::table('account_balances')->insert($key + ['balance' => (string) $total, 'updated_at' => now()->utc()]);
                $this->audit->record('account_balance.rebuilt', 'account_balance', $accountId,
                    source: 'console', clinicId: $clinicId, scope: 'clinic');
            } elseif (! $total->isEqualTo($current)) {
                throw new DomainException('Account balance differs from posted payments. Review the opening balance before correction.');
            }

            return (string) $total;
        }, 3);
    }

    private function stored(Builder $query): ?BigDecimal
    {
        $row = (clone $query)->lockForUpdate()->selectRaw('CAST(balance AS TEXT) AS amount')->first();

        return $row === null ? null : BigDecimal::of($row->amount);
    }

    // Reject values that cannot round-trip through SQLite numeric storage.
    public function checkPrecision(BigDecimal $value): void
    {
        $stored = DB::scalar('SELECT CAST(CAST(? AS NUMERIC) AS TEXT)', [(string) $value]);
        if (! $value->isEqualTo($stored) || $value->abs()->isGreaterThanOrEqualTo('1000000000000000')) {
            throw ValidationException::withMessages(['amount' => __('Invalid payment or unavailable selection.')]);
        }
    }
}
