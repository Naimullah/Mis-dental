<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryInvoiceStatus as InvoiceStatus;
use App\Enums\LaboratoryPaymentStatus as Status;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryPayment;
use App\Models\Users\User;
use App\Policies\LaboratoryPaymentPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\AccountBalanceService;
use App\Services\Finance\JournalEntries;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class LaboratoryPayments
{
    public function __construct(private readonly LaboratoryPaymentPolicy $policy, private readonly LaboratoryPaymentAudit $audit,
        private readonly AuditTrail $trail, private readonly AccountBalanceService $balances, private readonly JournalEntries $journals) {}

    /** @return Builder<LaboratoryPayment> */
    public function rows(LaboratoryInvoice $invoice): Builder
    {
        return LaboratoryPayment::where('clinic_id', $invoice->clinic_id)->where('laboratory_invoice_id', $invoice->id);
    }

    /** Settlement is invoice-wide even when an actor can see only some paying accounts. */
    public function paid(LaboratoryInvoice $invoice): BigDecimal
    {
        $total = BigDecimal::zero()->toScale(4);
        foreach ($this->rows($invoice)->where('status', 'posted')->selectRaw('CAST(amount AS TEXT) AS amount')->cursor() as $row) {
            $total = $total->plus($row->amount);
        }

        return $total;
    }

    /** @return array{LaboratoryInvoice,list<int>} */
    private function lock(User $actor, Clinic $clinic, int $invoiceId, string $action): array
    {
        $current = Clinic::lockForUpdate()->findOrFail($clinic->id);
        $ids = $this->policy->accounts($actor, $current)[$action] ?? [];
        abort_if(! $ids, 403);
        $invoice = LaboratoryInvoice::where('clinic_id', $current->id)->lockForUpdate()->findOrFail($invoiceId);

        return [$invoice, $ids];
    }

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, int $invoiceId, array $data, ?int $id = null): void
    {
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $data, $id): void {
            [$invoice,$allowed] = $this->lock($actor, $clinic, $invoiceId, $id === null ? 'create' : 'update');
            $account = (int) $data['financial_account_id'];
            $date = CarbonImmutable::parse($data['paid_at'], 'UTC')->utc()->format('Y-m-d H:i:s');
            $input = BigDecimal::of($data['amount']);
            $before = [];
            $fingerprint = null;
            if ($id === null) {
                $number = mb_strtoupper($data['payment_no']);
                if (mb_strlen($number) > 40) {
                    $this->fail('payment_no', 'Enter a payment number of up to 40 characters.');
                }
                $fingerprint = $this->audit->fingerprint([$invoiceId, $account, $number, (string) $input->toScale(4), $date]);
                $existing = LaboratoryPayment::where('clinic_id', $clinic->id)->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->laboratory_invoice_id !== $invoiceId || ! in_array($existing->financial_account_id, $allowed, true)) {
                        $this->fail('idempotency_key', 'This form was already used. Start a new payment.');
                    }
                    $this->audit->creator($existing, $fingerprint);

                    return;
                }
                if (LaboratoryPayment::where('clinic_id', $clinic->id)->where('payment_no', $number)->exists()) {
                    $this->fail('payment_no', 'This payment number is already in use in this clinic.');
                }
                $payment = new LaboratoryPayment;
                $payment->forceFill(['clinic_id' => $clinic->id, 'laboratory_invoice_id' => $invoiceId, 'payment_no' => $number,
                    'currency_code' => $invoice->currency_code, 'idempotency_key' => $data['idempotency_key']]);
            } else {
                $payment = $this->rows($invoice)->whereIn('financial_account_id', $allowed)->lockForUpdate()->findOrFail($id);
                if ($payment->status !== Status::Pending) {
                    $this->fail('payment', 'Only pending payments can be edited.');
                }
                $before = $payment->getAttributes();
            }
            $this->account($invoice, $account, $allowed);
            $amount = $this->amount($invoice, $input);
            $payment->forceFill(['financial_account_id' => $account, 'amount' => (string) $amount, 'paid_at' => $date]);
            if (! $payment->isDirty()) {
                return;
            }
            try {
                $this->persist($payment);
            } catch (UniqueConstraintViolationException) {
                $this->fail('payment_no', 'This payment number is already in use in this clinic.');
            }
            $stored = $this->rows($invoice)->findOrFail($payment->id);
            if (! $amount->isEqualTo($stored->amount)) {
                $this->fail('amount', 'This value cannot be stored accurately.');
            }
            $this->audit->record($actor, $payment, $id === null ? 'created' : 'updated', $before, $fingerprint);
        }, 3);
    }

    /** @param list<int> $allowed */
    private function account(LaboratoryInvoice $invoice, int $id, array $allowed, bool $reverse = false): bool
    {
        $account = DB::table('financial_accounts')->where('clinic_id', $invoice->clinic_id)->where('id', $id)
            ->whereIn('id', $allowed)->where('currency_code', $invoice->currency_code)
            ->when(! $reverse, fn ($q) => $q->where('is_active', true)->whereNull('deleted_at'))
            ->lockForUpdate()->first(['allow_negative']);
        if (! $account) {
            $this->fail('financial_account_id', 'Choose an available account in the invoice currency.');
        }

        return (bool) $account->allow_negative;
    }

    private function amount(LaboratoryInvoice $invoice, BigDecimal $input): BigDecimal
    {
        if (! in_array($invoice->status, [InvoiceStatus::Approved, InvoiceStatus::PartlyPaid], true)) {
            $this->fail('invoice', 'Only approved or partly paid laboratory invoices can be paid.');
        }
        $places = DB::table('currencies')->where('code', $invoice->currency_code)->where('is_active', true)->sharedLock()->value('minor_units');
        if (! is_int($places) || $places < 0 || $places > 4) {
            $this->fail('amount', 'Choose an active currency.');
        }
        $amount = $input->toScale($places, RoundingMode::HalfUp)->toScale(4);
        if (! $amount->isPositive()) {
            $this->fail('amount', 'Enter an amount greater than zero.');
        }
        if ($amount->plus($this->paid($invoice))->isGreaterThan($invoice->total_amount)) {
            $this->fail('amount', 'The amount is more than the unpaid balance.');
        }
        if (DB::getDriverName() === 'sqlite' && ! $amount->isEqualTo((string) DB::scalar('SELECT CAST(? AS NUMERIC)', [(string) $amount]))) {
            $this->fail('amount', 'This value cannot be stored accurately.');
        }

        return $amount;
    }

    public function post(User $actor, Clinic $clinic, int $invoiceId, int $id, int $expense, int $asset): void
    {
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $id, $expense, $asset): void {
            [$invoice,$allowed] = $this->lock($actor, $clinic, $invoiceId, 'post');
            $payment = $this->rows($invoice)->whereIn('financial_account_id', $allowed)->lockForUpdate()->findOrFail($id);
            if ($payment->status === Status::Posted) {
                $lines = DB::table('journal_entry_lines')->where('clinic_id', $clinic->id)->where('journal_entry_id', $payment->journal_entry_id);
                if (! (clone $lines)->where('account_id', $expense)->where('debit', '>', 0)->exists()
                    || ! $lines->where('account_id', $asset)->where('credit', '>', 0)->exists()) {
                    $this->fail('payment', 'This payment was posted with different accounts.');
                }

                return;
            }
            $before = $payment->getAttributes();
            $next = $payment->status->transition('post') ?? $this->invalid();
            if ($payment->paid_at->isFuture()) {
                $this->fail('paid_at', 'The payment time has not arrived yet.');
            }
            $negative = $this->account($invoice, $payment->financial_account_id, $allowed);
            $amount = $this->amount($invoice, BigDecimal::of($payment->amount));
            if (! $amount->isEqualTo($payment->amount)) {
                $this->fail('amount', 'Check the currency precision and edit the pending amount.');
            }
            $creator = $this->audit->creator($payment);
            $this->balances->adjust($clinic->id, $payment->financial_account_id, $amount->negated(), $negative);
            $journal = $this->journals->postLaboratoryPayment($actor, $clinic, $payment, $creator, $expense, $asset);
            $payment->journal_entry_id = $journal->id;
            $payment->status = $next;
            $this->persist($payment);
            $this->audit->record($actor, $payment, 'posted', $before);
            $this->settle($actor, $invoice);
        }, 3);
    }

    public function reverse(User $actor, Clinic $clinic, int $invoiceId, int $id, string $date, string $reason): void
    {
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $id, $date, $reason): void {
            [$invoice,$allowed] = $this->lock($actor, $clinic, $invoiceId, 'reverse');
            $payment = $this->rows($invoice)->whereIn('financial_account_id', $allowed)->lockForUpdate()->findOrFail($id);
            if ($payment->status === Status::Reversed) {
                $mirror = DB::table('journal_entries')->where('clinic_id', $clinic->id)
                    ->where('reversal_of_id', $payment->journal_entry_id)->where('status', 'posted')
                    ->first(['accounting_date', 'description']);
                if (! $mirror || $mirror->accounting_date !== $date || $mirror->description !== $reason) {
                    $this->invalid();
                }

                return;
            }
            $before = $payment->getAttributes();
            $payment->status = $payment->status->transition('reverse') ?? $this->invalid();
            if ($date < $payment->paid_at->utc()->toDateString()) {
                $this->fail('accounting_date', 'Reversal cannot precede payment.');
            }
            $this->account($invoice, $payment->financial_account_id, $allowed, true);
            $this->audit->record($actor, $payment, 'reversed', $before, reason: $reason);
            $this->journals->reverseLaboratoryPayment($actor, $clinic, $payment, $date, $reason);
            $this->balances->adjust($clinic->id, $payment->financial_account_id, BigDecimal::of($payment->amount), true);
            $this->persist($payment);
            $this->settle($actor, $invoice);
        }, 3);
    }

    private function settle(User $actor, LaboratoryInvoice $invoice): void
    {
        $paid = $this->paid($invoice);
        $next = $paid->isZero() ? InvoiceStatus::Approved : ($paid->isEqualTo($invoice->total_amount) ? InvoiceStatus::Paid : InvoiceStatus::PartlyPaid);
        if ($next === $invoice->status) {
            return;
        }
        $before = $invoice->status;
        $invoice->status = $next;
        if (! $invoice->save()) {
            throw new RuntimeException('Invoice settlement failed.');
        }
        $log = $this->trail->record('clinic.laboratory_invoice_settled', 'laboratory_invoice', $invoice->id, $actor, clinicId: $invoice->clinic_id);
        $this->trail->recordChanges($log, ['status' => [$before->value, $next->value]]);
    }

    private function persist(LaboratoryPayment $payment): void
    {
        if (! $payment->save()) {
            throw new RuntimeException('Payment write failed.');
        }
    }

    private function invalid(): never
    {
        $this->fail('payment', 'This payment cannot change to the requested status.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
