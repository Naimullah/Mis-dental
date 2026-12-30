<?php

namespace App\Services\Finance;

use App\Enums\DocumentType;
use App\Enums\PatientCreditNoteStatus;
use App\Enums\PatientPaymentStatus;
use App\Enums\PatientRefundStatus as Status;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\PatientCreditNote;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PatientRefund;
use App\Models\Users\User;
use App\Policies\PatientRefundPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\DocumentNumberSequences\DocumentNumberAllocator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OverflowException;
use RuntimeException;
use stdClass;

/**
 * Refunds of the patient payments of one branch. Every operation is checked against this exact branch. A refund returns
 * unallocated money of a posted payment, or money on an invoice that posted credit notes made larger than what is owed.
 * Every refund that is not rejected reserves its amount. Only paying moves money: it lowers the account balance. No
 * invoice changes and no journal entry is written. Audit rows carry ids, the number and states: never the reason or
 * amounts.
 */
final class PatientRefundService
{
    public function __construct(
        private readonly PatientRefundPolicy $policy,
        private readonly DocumentNumberAllocator $numbers,
        private readonly AuditTrail $audit,
        private readonly AccountBalanceService $balances,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  Validated by the controller.
     * @return array<string, mixed>
     */
    public function listing(User $actor, ClinicBranch $branch, array $filters): array
    {
        $branch = $this->authorize($actor, $branch, 'view');
        $query = PatientRefund::query()
            ->join('patient_payments as y', fn ($join) => $join->on('y.id', 'patient_refunds.payment_id')->on('y.clinic_id', 'patient_refunds.clinic_id'))
            ->join('patients as p', fn ($join) => $join->on('p.id', 'patient_refunds.patient_id')->on('p.clinic_id', 'patient_refunds.clinic_id'))
            ->join('financial_accounts as a', fn ($join) => $join->on('a.id', 'patient_refunds.financial_account_id')->on('a.clinic_id', 'patient_refunds.clinic_id'))
            ->leftJoin('invoices as i', fn ($join) => $join->on('i.id', 'patient_refunds.invoice_id')->on('i.clinic_id', 'patient_refunds.clinic_id'))
            ->where('patient_refunds.clinic_id', $branch->clinic_id)->where('y.collected_at_branch_id', $branch->getKey());

        if (($filters['q'] ?? '') !== '') {
            $like = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('patient_refunds.refund_no', 'like', $like)
                ->orWhere('y.receipt_no', 'like', $like)->orWhere('p.patient_no', 'like', $like));
        }
        if ($filters['status'] ?? null) {
            $query->where('patient_refunds.status', $filters['status']);
        }
        if ($filters['currency'] ?? null) {
            $query->where('patient_refunds.currency_code', strtoupper($filters['currency']));
        }
        // Creation dates are stored in UTC.
        if ($filters['from'] ?? null) {
            $query->where('patient_refunds.created_at', '>=', $filters['from'].' 00:00:00');
        }
        if ($filters['to'] ?? null) {
            $query->where('patient_refunds.created_at', '<=', $filters['to'].' 23:59:59');
        }

        $can = $this->policy->abilities($actor, $branch);
        $refunds = $query->orderBy('patient_refunds.'.($filters['sort'] ?? 'created_at'), $filters['dir'] ?? 'desc')
            ->orderByDesc('patient_refunds.id')
            ->paginate(20, ['patient_refunds.*', 'y.receipt_no', 'p.patient_no', 'i.invoice_no', 'a.code as account_code'])
            ->appends($filters)
            ->through(fn (PatientRefund $refund) => [
                'id' => $refund->id, 'refund_no' => $refund->refund_no, 'receipt_no' => $refund->getAttribute('receipt_no'),
                'patient_no' => $refund->getAttribute('patient_no'), 'invoice_no' => $refund->getAttribute('invoice_no'),
                'financial_account_id' => $refund->financial_account_id, 'account_code' => $refund->getAttribute('account_code'),
                'amount' => $refund->amount, 'currency_code' => $refund->currency_code, 'reason' => $refund->reason,
                'status' => $refund->status->value, 'created_at' => $refund->created_at->toIso8601String(),
                'own' => $refund->requested_by === (int) $actor->getKey(),
            ]);

        $accounts = $can['create'] || $can['update']
            ? $this->accounts($branch)->orderBy('code')->get(['id', 'code', 'name', 'currency_code']) : [];

        return ['refunds' => $refunds, 'accounts' => $accounts, 'can' => $can];
    }

    /** @return array<string, mixed>|null The posted payment with this receipt number and what can still be refunded. */
    public function refundable(User $actor, ClinicBranch $branch, string $receiptNo): ?array
    {
        $branch = $this->authorize($actor, $branch, 'create');
        $payment = $this->payments($branch)->where('receipt_no', trim($receiptNo))->first();
        if ($payment === null) {
            return null;
        }

        $invoices = [];
        $rows = DB::table('payment_allocations as l')
            ->join('invoices as i', fn ($join) => $join->on('i.id', 'l.invoice_id')->on('i.clinic_id', 'l.clinic_id'))
            ->where('l.clinic_id', $payment->clinic_id)->where('l.payment_id', $payment->id)
            ->distinct()->orderBy('i.id')->get(['i.id', 'i.invoice_no']);
        foreach ($rows as $row) {
            $available = $this->available($payment, (int) $row->id);
            if ($available->isPositive()) {
                $invoices[] = ['id' => (int) $row->id, 'invoice_no' => $row->invoice_no, 'available' => (string) $available->toScale(4)];
            }
        }

        return [
            'id' => $payment->id, 'receipt_no' => $payment->receipt_no, 'currency_code' => $payment->currency_code,
            'patient_no' => DB::table('patients')->where('clinic_id', $payment->clinic_id)->where('id', $payment->patient_id)->value('patient_no'),
            'amount' => $payment->amount, 'financial_account_id' => $payment->financial_account_id,
            'free' => (string) $this->available($payment, null)->toScale(4), 'invoices' => $invoices,
        ];
    }

    /**
     * A repeated request with the same key and the same data returns the first refund.
     *
     * @param  array<string, mixed>  $data  Input validated by PatientRefundRequest.
     */
    public function create(User $actor, ClinicBranch $branch, array $data): PatientRefund
    {
        return DB::transaction(function () use ($actor, $branch, $data): PatientRefund {
            $branch = $this->authorize($actor, $branch, 'create');
            $payment = $this->payment($branch, (int) $data['payment_id']);
            $invoiceId = isset($data['invoice_id']) ? (int) $data['invoice_id'] : null;
            $accountId = (int) $data['financial_account_id'];

            $existing = PatientRefund::query()->where('clinic_id', $branch->clinic_id)->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                $same = $existing->payment_id === $payment->id && $existing->invoice_id === $invoiceId
                    && $existing->financial_account_id === $accountId && $existing->requested_by === (int) $actor->getKey()
                    && $existing->reason === $data['reason'] && BigDecimal::of($existing->amount)->isEqualTo((string) $data['amount']);
                if (! $same) {
                    $this->fail('idempotency_key', 'This form was already used. Start a new refund.');
                }

                return $existing;
            }

            if ($invoiceId !== null && ! DB::table('payment_allocations')->where('clinic_id', $branch->clinic_id)
                ->where('payment_id', $payment->id)->where('invoice_id', $invoiceId)->exists()) {
                $this->fail('invoice_id', 'Choose an invoice this payment was allocated to.');
            }
            $this->account($branch, $payment->currency_code, $accountId);
            $amount = $this->amount($payment, $invoiceId, (string) $data['amount']);

            $moment = now();
            try {
                $number = $this->numbers->allocate((int) $branch->clinic_id, (int) $branch->getKey(), DocumentType::Refund, $moment, $actor);
            } catch (DomainException|OverflowException) {
                $this->fail('refund', 'No refund number is available. Check the document numbering of this branch.');
            }

            $now = $moment->utc()->format('Y-m-d H:i:s');
            $refund = new PatientRefund;
            $refund->forceFill([
                'clinic_id' => $payment->clinic_id, 'patient_id' => $payment->patient_id, 'payment_id' => $payment->id,
                'invoice_id' => $invoiceId, 'financial_account_id' => $accountId, 'refund_no' => $number, 'amount' => $amount,
                'currency_code' => $payment->currency_code, 'reason' => $data['reason'], 'status' => Status::Requested,
                'requested_by' => $actor->getKey(), 'idempotency_key' => $data['idempotency_key'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->save($refund);
            $this->record($actor, $refund, 'requested', ['refund_no' => [null, $number], 'status' => [null, Status::Requested->value]]);

            return $refund;
        }, 3);
    }

    /** @param array<string, mixed> $data Input validated by PatientRefundRequest. Only a requested refund is edited. */
    public function update(User $actor, ClinicBranch $branch, int $refundId, array $data): PatientRefund
    {
        return DB::transaction(function () use ($actor, $branch, $refundId, $data): PatientRefund {
            $branch = $this->authorize($actor, $branch, 'update');
            $refund = $this->refund($branch, $refundId);
            if ($refund->status !== Status::Requested) {
                $this->fail('refund', 'Only a requested refund can be edited.');
            }
            $payment = $this->payment($branch, $refund->payment_id);
            $accountId = (int) $data['financial_account_id'];
            $this->account($branch, $payment->currency_code, $accountId);
            $amount = $this->amount($payment, $refund->invoice_id, (string) $data['amount'], $refund->id);

            $changes = [];
            if (! BigDecimal::of($refund->amount)->isEqualTo($amount)) {
                $changes['amount'] = [null, 'changed'];
            }
            if ($refund->reason !== $data['reason']) {
                $changes['reason'] = [null, 'changed'];
            }
            if ($refund->financial_account_id !== $accountId) {
                $changes['financial_account_id'] = [(string) $refund->financial_account_id, (string) $accountId];
            }
            if ($changes === []) {
                return $refund;
            }

            $refund->forceFill(['amount' => $amount, 'reason' => $data['reason'], 'financial_account_id' => $accountId, 'updated_at' => $this->now()]);
            $this->save($refund);
            $this->record($actor, $refund, 'updated', $changes);

            return $refund;
        }, 3);
    }

    public function approve(User $actor, ClinicBranch $branch, int $refundId): void
    {
        DB::transaction(function () use ($actor, $branch, $refundId): void {
            $branch = $this->authorize($actor, $branch, 'approve');
            $refund = $this->refund($branch, $refundId);
            $from = $this->requireMove($refund, Status::Approved);
            if ($refund->requested_by === (int) $actor->getKey()) {
                $this->fail('refund', 'You cannot approve your own refund.');
            }
            $this->payment($branch, $refund->payment_id);

            $now = $this->now();
            $refund->forceFill(['status' => Status::Approved, 'approved_by' => $actor->getKey(), 'approved_at' => $now, 'updated_at' => $now]);
            $this->save($refund);
            $this->record($actor, $refund, 'approved', ['status' => [$from->value, Status::Approved->value]]);
        }, 3);
    }

    /** The approve permission rejects any live refund; the update permission only one's own request. */
    public function reject(User $actor, ClinicBranch $branch, int $refundId): void
    {
        DB::transaction(function () use ($actor, $branch, $refundId): void {
            $branch = $this->authorize($actor, $branch, 'view');
            $refund = $this->refund($branch, $refundId);
            $own = $refund->status === Status::Requested && $refund->requested_by === (int) $actor->getKey()
                && $this->policy->abilities($actor, $branch)['update'];
            if (! $own) {
                $this->policy->authorize($actor, $branch, 'approve');
            }
            $from = $this->requireMove($refund, Status::Rejected);

            $now = $this->now();
            $refund->forceFill(['status' => Status::Rejected, 'rejected_by' => $actor->getKey(), 'rejected_at' => $now, 'updated_at' => $now]);
            $this->save($refund);
            $this->record($actor, $refund, 'rejected', ['status' => [$from->value, Status::Rejected->value]]);
        }, 3);
    }

    /** Sends the money: the account balance goes down in the same transaction. Paying a paid refund again does nothing. */
    public function pay(User $actor, ClinicBranch $branch, int $refundId): void
    {
        DB::transaction(function () use ($actor, $branch, $refundId): void {
            $branch = $this->authorize($actor, $branch, 'pay');
            $refund = $this->refund($branch, $refundId);
            if ($refund->status === Status::Paid) {
                return;
            }
            $from = $this->requireMove($refund, Status::Paid);
            $payment = $this->payment($branch, $refund->payment_id);
            $account = $this->account($branch, $payment->currency_code, $refund->financial_account_id);
            $amount = $this->amount($payment, $refund->invoice_id, $refund->amount, $refund->id);

            $this->balances->adjust((int) $refund->clinic_id, $refund->financial_account_id, BigDecimal::of($amount)->negated(),
                (bool) $account->allow_negative, 'The account balance is too low for this refund.');
            $now = $this->now();
            $refund->forceFill(['status' => Status::Paid, 'paid_by' => $actor->getKey(), 'refunded_at' => $now, 'updated_at' => $now]);
            $this->save($refund);
            $this->record($actor, $refund, 'paid', ['status' => [$from->value, Status::Paid->value]]);
        }, 3);
    }

    /**
     * What can still be refunded: of the unallocated money (no invoice), or of what this payment put on an invoice, never
     * above the invoice's excess after posted credit notes. `$except` leaves the refund being changed out of the sums.
     */
    private function available(PatientPayment $payment, ?int $invoiceId, ?int $except = null): BigDecimal
    {
        $clinic = (int) $payment->clinic_id;
        $allocated = fn (array $where): BigDecimal => DB::table('payment_allocations')->where('clinic_id', $clinic)->where($where)
            ->selectRaw('CAST(applied_amount AS TEXT) AS amount')->pluck('amount')
            ->reduce(fn (BigDecimal $sum, $amount) => $sum->plus((string) $amount), BigDecimal::zero());

        if ($invoiceId === null) {
            $available = BigDecimal::of($payment->amount)->minus($allocated(['payment_id' => $payment->id]))
                ->minus(PatientRefund::live($clinic, ['payment_id' => $payment->id, 'invoice_id' => null], $except));
        } else {
            $total = (string) DB::table('invoices')->where('clinic_id', $clinic)->where('id', $invoiceId)
                ->selectRaw('CAST(grand_total_snapshot AS TEXT) AS amount')->value('amount');
            $ofPayment = $allocated(['payment_id' => $payment->id, 'invoice_id' => $invoiceId])
                ->minus(PatientRefund::live($clinic, ['payment_id' => $payment->id, 'invoice_id' => $invoiceId], $except));
            $excess = $allocated(['invoice_id' => $invoiceId])
                ->plus(PatientCreditNote::total($clinic, $invoiceId, [PatientCreditNoteStatus::Posted]))
                ->minus($total)->minus(PatientRefund::live($clinic, ['invoice_id' => $invoiceId], $except));
            $available = $excess->isLessThan($ofPayment) ? $excess : $ofPayment;
        }

        return $available->isNegative() ? BigDecimal::zero() : $available;
    }

    private function amount(PatientPayment $payment, ?int $invoiceId, string $given, ?int $except = null): string
    {
        $minor = max(0, (int) DB::table('currencies')->where('code', $payment->currency_code)->value('minor_units'));
        $amount = BigDecimal::of($given);
        if (! $amount->isPositive()) {
            $this->fail('amount', 'Enter an amount above zero.');
        }
        if (! $amount->toScale($minor, RoundingMode::HalfUp)->isEqualTo($amount)) {
            $this->fail('amount', 'The amount has more decimals than the currency allows.');
        }
        if ($amount->isGreaterThan($this->available($payment, $invoiceId, $except))) {
            $this->fail('amount', 'The amount is more than can be refunded.');
        }

        return (string) $amount->toScale($minor, RoundingMode::HalfUp);
    }

    /** Accounts money may leave from: active, of the branch's legal entity, this branch's or entity-wide. */
    private function accounts(ClinicBranch $branch): Builder
    {
        return DB::table('financial_accounts')->where('clinic_id', $branch->clinic_id)->where('legal_entity_id', $branch->legal_entity_id)
            ->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->getKey()));
    }

    private function account(ClinicBranch $branch, string $currency, int $accountId): stdClass
    {
        $account = $this->accounts($branch)->where('id', $accountId)->where('currency_code', $currency)->lockForUpdate()->first(['id', 'allow_negative']);
        if ($account === null) {
            $this->fail('financial_account_id', 'Choose an available account in the payment currency.');
        }

        return $account;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<PatientPayment> */
    private function payments(ClinicBranch $branch): \Illuminate\Database\Eloquent\Builder
    {
        return PatientPayment::query()->where('clinic_id', $branch->clinic_id)->where('collected_at_branch_id', $branch->getKey())
            ->where('status', PatientPaymentStatus::Posted->value);
    }

    /** A payment of another clinic or branch is not found; one that is not posted takes no refund. */
    private function payment(ClinicBranch $branch, int $paymentId): PatientPayment
    {
        $payment = PatientPayment::query()->where('clinic_id', $branch->clinic_id)->where('collected_at_branch_id', $branch->getKey())
            ->lockForUpdate()->findOrFail($paymentId);
        if ($payment->status !== PatientPaymentStatus::Posted) {
            $this->fail('payment_id', 'Choose a posted payment of this branch.');
        }

        return $payment;
    }

    private function refund(ClinicBranch $branch, int $refundId): PatientRefund
    {
        return PatientRefund::query()->where('clinic_id', $branch->clinic_id)
            ->whereIn('payment_id', PatientPayment::query()->where('clinic_id', $branch->clinic_id)->where('collected_at_branch_id', $branch->getKey())->select('id'))
            ->lockForUpdate()->findOrFail($refundId);
    }

    private function requireMove(PatientRefund $refund, Status $to): Status
    {
        if (! $refund->status->canMoveTo($to)) {
            $this->fail('refund', 'This refund cannot be changed that way.');
        }

        return $refund->status;
    }

    private function authorize(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        $this->policy->authorize($actor, $branch, $action);

        return $branch;
    }

    private function save(PatientRefund $refund): void
    {
        try {
            if (! $refund->save()) {
                throw new RuntimeException('Refund save failed.');
            }
        } catch (QueryException) {
            // The original message carries the bound values, the reason among them.
            throw new RuntimeException('Refund save failed.');
        }
    }

    private function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, PatientRefund $refund, string $event, array $changes): void
    {
        $eventId = $this->audit->record('patient_refund.'.$event, 'patient_refund', $refund->getKey(), $actor, clinicId: (int) $refund->clinic_id);
        $this->audit->recordChanges($eventId, [
            'payment_id' => [null, (string) $refund->payment_id],
            'invoice_id' => [null, $refund->invoice_id === null ? null : (string) $refund->invoice_id],
            'financial_account_id' => [null, (string) $refund->financial_account_id],
            ...$changes,
        ]);
    }
}
