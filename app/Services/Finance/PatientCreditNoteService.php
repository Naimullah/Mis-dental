<?php

namespace App\Services\Finance;

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\PatientCreditNoteStatus as Status;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\Invoice;
use App\Models\Finance\PatientCreditNote;
use App\Models\Users\User;
use App\Policies\PatientCreditNotePolicy;
use App\Services\Audit\AuditTrail;
use App\Services\DocumentNumberSequences\DocumentNumberAllocator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OverflowException;
use RuntimeException;

/**
 * Credit notes of one branch. Every operation is checked against this exact branch. A note is a separate record: the
 * invoice keeps its amounts, and only posting moves its state. Posting locks the invoice and makes it `credited` when
 * posted credits reach its total, else `paid` when payments and credits do. No money moves and no journal entry is
 * written. Audit rows carry ids, the number and states: never the reason or amounts.
 */
final class PatientCreditNoteService
{
    private const CREDITABLE = [InvoiceStatus::Issued, InvoiceStatus::PartlyPaid, InvoiceStatus::Paid];

    public function __construct(
        private readonly PatientCreditNotePolicy $policy,
        private readonly DocumentNumberAllocator $numbers,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  Validated by the controller.
     * @return array<string, mixed>
     */
    public function listing(User $actor, ClinicBranch $branch, array $filters): array
    {
        $branch = $this->authorize($actor, $branch, 'view');
        $query = PatientCreditNote::query()
            ->join('invoices as i', fn ($join) => $join->on('i.id', 'patient_credit_notes.invoice_id')->on('i.clinic_id', 'patient_credit_notes.clinic_id'))
            ->join('patients as p', fn ($join) => $join->on('p.id', 'patient_credit_notes.patient_id')->on('p.clinic_id', 'patient_credit_notes.clinic_id'))
            ->where('patient_credit_notes.clinic_id', $branch->clinic_id)->where('patient_credit_notes.branch_id', $branch->getKey());

        if (($filters['q'] ?? '') !== '') {
            $like = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('patient_credit_notes.credit_note_no', 'like', $like)
                ->orWhere('i.invoice_no', 'like', $like)->orWhere('p.patient_no', 'like', $like));
        }
        if ($filters['status'] ?? null) {
            $query->where('patient_credit_notes.status', $filters['status']);
        }
        if ($filters['currency'] ?? null) {
            $query->where('patient_credit_notes.currency_code', strtoupper($filters['currency']));
        }
        // Creation dates are stored in UTC.
        if ($filters['from'] ?? null) {
            $query->where('patient_credit_notes.created_at', '>=', $filters['from'].' 00:00:00');
        }
        if ($filters['to'] ?? null) {
            $query->where('patient_credit_notes.created_at', '<=', $filters['to'].' 23:59:59');
        }

        $can = $this->policy->abilities($actor, $branch);
        $notes = $query->orderBy('patient_credit_notes.'.($filters['sort'] ?? 'created_at'), $filters['dir'] ?? 'desc')
            ->orderByDesc('patient_credit_notes.id')
            ->paginate(20, ['patient_credit_notes.*', 'i.invoice_no', 'p.patient_no'])
            ->appends($filters)
            ->through(fn (PatientCreditNote $note) => [
                'id' => $note->id, 'credit_note_no' => $note->credit_note_no, 'invoice_no' => $note->getAttribute('invoice_no'),
                'patient_no' => $note->getAttribute('patient_no'), 'amount' => $note->amount, 'currency_code' => $note->currency_code,
                'reason' => $note->reason, 'status' => $note->status->value, 'created_at' => $note->created_at->toIso8601String(),
                'own' => $note->created_by === (int) $actor->getKey(),
            ]);

        return ['notes' => $notes, 'can' => $can];
    }

    /** @return array<string, mixed>|null The invoice with this number that can take a credit, and how much is left. */
    public function creditable(User $actor, ClinicBranch $branch, string $invoiceNo): ?array
    {
        $branch = $this->authorize($actor, $branch, 'create');
        $invoice = Invoice::query()->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())
            ->where('invoice_no', trim($invoiceNo))->whereIn('status', array_column(self::CREDITABLE, 'value'))->first();
        if ($invoice === null) {
            return null;
        }

        return [
            'id' => $invoice->id, 'invoice_no' => $invoice->invoice_no, 'currency_code' => $invoice->currency_code,
            'patient_no' => DB::table('patients')->where('clinic_id', $invoice->clinic_id)->where('id', $invoice->patient_id)->value('patient_no'),
            'total' => $invoice->grand_total_snapshot,
            'available' => (string) $this->available($invoice)->toScale(4),
        ];
    }

    /** @param array<string, mixed> $data Input validated by PatientCreditNoteRequest. */
    public function create(User $actor, ClinicBranch $branch, array $data): PatientCreditNote
    {
        return DB::transaction(function () use ($actor, $branch, $data): PatientCreditNote {
            $branch = $this->authorize($actor, $branch, 'create');
            $invoice = $this->invoice($branch, (int) $data['invoice_id']);
            $this->requireCreditable($invoice);
            $amount = $this->amount($invoice, (string) $data['amount']);

            $moment = now();
            try {
                $number = $this->numbers->allocate((int) $branch->clinic_id, (int) $branch->getKey(), DocumentType::CreditNote, $moment, $actor);
            } catch (DomainException|OverflowException) {
                throw ValidationException::withMessages(['credit_note' => __('No credit note number is available. Check the document numbering of this branch.')]);
            }

            $now = $moment->utc()->format('Y-m-d H:i:s');
            $note = new PatientCreditNote;
            $note->forceFill([
                'clinic_id' => $invoice->clinic_id, 'branch_id' => $invoice->branch_id, 'patient_id' => $invoice->patient_id,
                'invoice_id' => $invoice->getKey(), 'credit_note_no' => $number, 'amount' => $amount,
                'currency_code' => $invoice->currency_code, 'reason' => $data['reason'] ?? null, 'status' => Status::Draft,
                'created_by' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->save($note);
            $this->record($actor, $note, 'created', ['credit_note_no' => [null, $number], 'status' => [null, Status::Draft->value]]);

            return $note;
        }, 3);
    }

    /** @param array<string, mixed> $data Input validated by PatientCreditNoteRequest. Only a draft is edited. */
    public function update(User $actor, ClinicBranch $branch, int $noteId, array $data): PatientCreditNote
    {
        return DB::transaction(function () use ($actor, $branch, $noteId, $data): PatientCreditNote {
            $branch = $this->authorize($actor, $branch, 'update');
            $note = $this->note($branch, $noteId);
            if ($note->status !== Status::Draft) {
                throw ValidationException::withMessages(['credit_note' => __('Only a draft credit note can be edited.')]);
            }
            $invoice = $this->invoice($branch, $note->invoice_id);
            $this->requireCreditable($invoice);
            $amount = $this->amount($invoice, (string) $data['amount'], $note->id);
            $reason = $data['reason'] ?? null;

            $changes = [];
            if (! BigDecimal::of($note->amount)->isEqualTo($amount)) {
                $changes['amount'] = [null, 'changed'];
            }
            if ($note->reason !== $reason) {
                $changes['reason'] = [null, 'changed'];
            }
            if ($changes === []) {
                return $note;
            }

            $note->forceFill(['amount' => $amount, 'reason' => $reason, 'updated_at' => $this->now()]);
            $this->save($note);
            $this->record($actor, $note, 'updated', $changes);

            return $note;
        }, 3);
    }

    public function approve(User $actor, ClinicBranch $branch, int $noteId): void
    {
        DB::transaction(function () use ($actor, $branch, $noteId): void {
            $branch = $this->authorize($actor, $branch, 'approve');
            $note = $this->note($branch, $noteId);
            $from = $this->requireMove($note, Status::Approved);
            if ($note->created_by === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['credit_note' => __('You cannot approve your own credit note.')]);
            }
            $this->requireCreditable($this->invoice($branch, $note->invoice_id));

            $now = $this->now();
            $note->forceFill(['status' => Status::Approved, 'approved_by' => $actor->getKey(), 'approved_at' => $now, 'updated_at' => $now]);
            $this->save($note);
            $this->record($actor, $note, 'approved', ['status' => [$from->value, Status::Approved->value]]);
        }, 3);
    }

    public function post(User $actor, ClinicBranch $branch, int $noteId): void
    {
        DB::transaction(function () use ($actor, $branch, $noteId): void {
            $branch = $this->authorize($actor, $branch, 'approve');
            $note = $this->note($branch, $noteId);
            $from = $this->requireMove($note, Status::Posted);
            $invoice = $this->invoice($branch, $note->invoice_id);
            $this->requireCreditable($invoice);

            $total = BigDecimal::of($invoice->grand_total_snapshot);
            $credited = PatientCreditNote::total((int) $note->clinic_id, $note->invoice_id, [Status::Posted])->plus($note->amount);
            if ($credited->isGreaterThan($total)) {
                throw ValidationException::withMessages(['credit_note' => __('Credit notes would be larger than the invoice.')]);
            }

            $now = $this->now();
            $note->forceFill(['status' => Status::Posted, 'posted_by' => $actor->getKey(), 'posted_at' => $now, 'updated_at' => $now]);
            $this->save($note);

            $changes = ['status' => [$from->value, Status::Posted->value]];
            $before = $invoice->status;
            $after = $this->invoiceState($invoice, $credited);
            if ($after !== $before) {
                $this->moveInvoice($actor, $invoice, $after, $now);
                $changes['invoice_status'] = [$before->value, $after->value];
            }
            $this->record($actor, $note, 'posted', $changes);
        }, 3);
    }

    /** A draft needs the update permission, an approved note the approve permission. */
    public function cancel(User $actor, ClinicBranch $branch, int $noteId): void
    {
        DB::transaction(function () use ($actor, $branch, $noteId): void {
            $branch = $this->authorize($actor, $branch, 'view');
            $note = $this->note($branch, $noteId);
            $this->policy->authorize($actor, $branch, $note->status === Status::Draft ? 'update' : 'approve');
            $from = $this->requireMove($note, Status::Cancelled);

            $now = $this->now();
            $note->forceFill(['status' => Status::Cancelled, 'cancelled_by' => $actor->getKey(), 'cancelled_at' => $now, 'updated_at' => $now]);
            $this->save($note);
            $this->record($actor, $note, 'cancelled', ['status' => [$from->value, Status::Cancelled->value]]);
        }, 3);
    }

    private function invoiceState(Invoice $invoice, BigDecimal $credited): InvoiceStatus
    {
        $total = BigDecimal::of($invoice->grand_total_snapshot);
        if ($credited->isEqualTo($total)) {
            return InvoiceStatus::Credited;
        }

        $paid = DB::table('payment_allocations')->where('clinic_id', $invoice->clinic_id)->where('invoice_id', $invoice->getKey())
            ->selectRaw('CAST(applied_amount AS TEXT) AS amount')->pluck('amount')
            ->reduce(fn (BigDecimal $sum, $amount) => $sum->plus((string) $amount), BigDecimal::zero());

        return $paid->plus($credited)->isGreaterThanOrEqualTo($total) ? InvoiceStatus::Paid : $invoice->status;
    }

    private function moveInvoice(User $actor, Invoice $invoice, InvoiceStatus $to, string $now): void
    {
        $from = $invoice->status;
        DB::table('invoices')->where('clinic_id', $invoice->clinic_id)->where('id', $invoice->getKey())
            ->update(['status' => $to->value, 'updated_at' => $now]);
        DB::table('invoice_events')->insert(['clinic_id' => $invoice->clinic_id, 'invoice_id' => $invoice->getKey(),
            'from_status' => $from->value, 'to_status' => $to->value, 'actor_id' => $actor->getKey(), 'occurred_at' => $now]);
    }

    /** What may still be credited: the total less every note that is not cancelled. */
    private function available(Invoice $invoice, ?int $except = null): BigDecimal
    {
        return BigDecimal::of($invoice->grand_total_snapshot)->minus(PatientCreditNote::total(
            (int) $invoice->clinic_id, (int) $invoice->getKey(), [Status::Draft, Status::Approved, Status::Posted], $except));
    }

    private function amount(Invoice $invoice, string $given, ?int $except = null): string
    {
        $minor = max(0, (int) DB::table('currencies')->where('code', $invoice->currency_code)->value('minor_units'));
        $amount = BigDecimal::of($given);
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount above zero.')]);
        }
        if (! $amount->toScale($minor, RoundingMode::HalfUp)->isEqualTo($amount)) {
            throw ValidationException::withMessages(['amount' => __('The amount has more decimals than the currency allows.')]);
        }
        if ($amount->isGreaterThan($this->available($invoice, $except))) {
            throw ValidationException::withMessages(['amount' => __('Credit notes would be larger than the invoice.')]);
        }

        return (string) $amount->toScale($minor, RoundingMode::HalfUp);
    }

    private function requireCreditable(Invoice $invoice): void
    {
        if (! in_array($invoice->status, self::CREDITABLE, true)) {
            throw ValidationException::withMessages(['credit_note' => __('Only an issued, partly paid or paid invoice can be credited.')]);
        }
    }

    private function requireMove(PatientCreditNote $note, Status $to): Status
    {
        if (! $note->status->canMoveTo($to)) {
            throw ValidationException::withMessages(['credit_note' => __('This credit note cannot be changed that way.')]);
        }

        return $note->status;
    }

    private function authorize(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        $this->policy->authorize($actor, $branch, $action);

        return $branch;
    }

    private function invoice(ClinicBranch $branch, int $invoiceId): Invoice
    {
        return Invoice::query()->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->lockForUpdate()->findOrFail($invoiceId);
    }

    private function note(ClinicBranch $branch, int $noteId): PatientCreditNote
    {
        return PatientCreditNote::query()->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->lockForUpdate()->findOrFail($noteId);
    }

    private function save(PatientCreditNote $note): void
    {
        try {
            if (! $note->save()) {
                throw new RuntimeException('Credit note save failed.');
            }
        } catch (QueryException) {
            // The original message carries the bound values, the reason among them.
            throw new RuntimeException('Credit note save failed.');
        }
    }

    private function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, PatientCreditNote $note, string $event, array $changes): void
    {
        $eventId = $this->audit->record('patient_credit_note.'.$event, 'patient_credit_note', $note->getKey(), $actor, clinicId: (int) $note->clinic_id);
        $this->audit->recordChanges($eventId, ['invoice_id' => [null, (string) $note->invoice_id], ...$changes]);
    }
}
