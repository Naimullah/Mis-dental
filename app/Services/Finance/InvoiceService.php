<?php

namespace App\Services\Finance;

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\Invoice;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use App\Policies\InvoicePolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\DocumentNumberSequences\DocumentNumberAllocator;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use OverflowException;
use RuntimeException;

/**
 * Invoices of one branch. Every operation is checked against this exact branch and limited to its clinic and branch.
 * A draft is created and edited (due date and notes only), then issued or voided; an issued invoice changes state only.
 * The number is taken from the numbering policy at issue, inside the same transaction. Totals are never taken from
 * input: they stay zero until invoice lines exist, so no invoice can be issued before then. Nothing is deleted.
 * Audit rows carry ids, states, the number and the due date: never notes, amounts or the void reason.
 */
final class InvoiceService
{
    public function __construct(
        private readonly InvoicePolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly DocumentNumberAllocator $numbers,
        private readonly InvoiceCalculator $calculator,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<Invoice> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        return $this->scope($this->authorize($actor, $branch, 'view'));
    }

    /** Whether a new draft may be opened here: the branch is linked to a registered legal entity and is not closed. */
    public function openable(ClinicBranch $branch): bool
    {
        return $branch->getRawOriginal('status') !== 'closed' && $branch->legal_entity_id !== null
            && DB::table('clinic_legal_entities')->where('clinic_id', $branch->clinic_id)->where('id', $branch->legal_entity_id)
                ->where('registration_status', 'registered')->exists();
    }

    /**
     * Patients the create form may offer: visible to this branch and not merged, matched by number or name.
     *
     * @return list<array{id: int, patient_no: string, name: string}>
     */
    public function billablePatients(User $actor, ClinicBranch $branch, string $term): array
    {
        $branch = $this->authorize($actor, $branch, 'create');
        $query = $this->patients->clinicalPatients($branch)->where('patients.status', '!=', PatientStatus::Merged->value);
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(patient_no LIKE ? ESCAPE '!' OR (first_name || ' ' || COALESCE(last_name, '')) LIKE ? ESCAPE '!')", [$like, $like]);
        }

        return array_values($query->orderBy('patient_no')->limit(20)->get(['patients.id', 'patient_no', 'first_name', 'last_name'])
            ->map(fn (Patient $patient): array => ['id' => (int) $patient->getKey(), 'patient_no' => (string) $patient->getAttribute('patient_no'),
                'name' => trim($patient->getAttribute('first_name').' '.$patient->getAttribute('last_name'))])->all());
    }

    /** @param array<string, mixed> $data Input validated by InvoiceRequest. */
    public function create(User $actor, ClinicBranch $branch, array $data): Invoice
    {
        return DB::transaction(function () use ($actor, $branch, $data): Invoice {
            $branch = $this->authorize($actor, $branch, 'create');
            $legalEntityId = $this->requireOpenBranch($branch);
            $patientId = $this->requireBillablePatient($branch, (int) $data['patient_id']);
            $currency = (string) ($data['currency_code'] ?? $branch->currency_code ?? '');
            $this->requireActiveCurrency($currency);

            $now = $this->now();
            $invoice = new Invoice(['due_date' => $data['due_date'] ?? null, 'notes' => $data['notes'] ?? null]);
            $invoice->forceFill([
                'clinic_id' => (int) $branch->clinic_id, 'branch_id' => (int) $branch->getKey(), 'legal_entity_id' => $legalEntityId,
                'patient_id' => $patientId, 'currency_code' => $currency, 'created_by' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->save($invoice);
            $this->event($actor, $invoice, null, InvoiceStatus::Draft);
            $this->record($actor, $invoice, 'created', [
                'patient_id' => [null, (string) $patientId], 'legal_entity_id' => [null, (string) $legalEntityId],
                'currency_code' => [null, $currency], 'status' => [null, InvoiceStatus::Draft->value],
                'due_date' => [null, $invoice->due_date?->format('Y-m-d')],
            ]);

            return $invoice;
        }, 3);
    }

    /** @param array<string, mixed> $data Input validated by InvoiceRequest. */
    public function update(User $actor, ClinicBranch $branch, int $invoiceId, array $data): Invoice
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId, $data): Invoice {
            $branch = $this->authorize($actor, $branch, 'update');
            $invoice = $this->scope($branch)->lockForUpdate()->findOrFail($invoiceId);
            if ($invoice->status !== InvoiceStatus::Draft) {
                throw ValidationException::withMessages(['invoice' => __('Only a draft invoice can be edited.')]);
            }

            $changes = [];
            $old = $invoice->due_date?->format('Y-m-d');
            $new = $data['due_date'] ?? null;
            if ($old !== $new) {
                $changes['due_date'] = [$old, $new];
                $invoice->fill(['due_date' => $new]);
            }
            $notes = $data['notes'] ?? null;
            if ($invoice->notes !== $notes) {
                $changes['notes'] = [null, 'changed'];
                $invoice->notes = $notes;
            }
            if ($changes === []) {
                return $invoice;
            }
            $invoice->forceFill(['updated_at' => $this->now()]);
            $this->save($invoice);
            $this->record($actor, $invoice, 'updated', $changes);

            return $invoice;
        }, 3);
    }

    /**
     * Numbers and freezes a draft. The issue date is today in the branch's time zone; a missing due date comes from the
     * branch's invoice due days.
     */
    public function issue(User $actor, ClinicBranch $branch, int $invoiceId): Invoice
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId): Invoice {
            $branch = $this->authorize($actor, $branch, 'issue');
            $invoice = $this->scope($branch)->lockForUpdate()->findOrFail($invoiceId);
            if (! $invoice->status->canMoveTo(InvoiceStatus::Issued) || $invoice->status !== InvoiceStatus::Draft) {
                throw ValidationException::withMessages(['invoice' => __('Only a draft invoice can be issued.')]);
            }
            if ($this->requireOpenBranch($branch) !== $invoice->legal_entity_id) {
                throw ValidationException::withMessages(['invoice' => __('The legal entity of the branch has changed. Void this draft and create a new one.')]);
            }
            $this->requireBillablePatient($branch, $invoice->patient_id);
            $this->requireActiveCurrency($invoice->currency_code);
            if ((float) $invoice->grand_total_snapshot <= 0) {
                throw ValidationException::withMessages(['invoice' => __('An invoice with a zero total cannot be issued.')]);
            }
            $locale = $branch->default_locale_code;
            $zone = $branch->time_zone;
            if ($locale === null || $zone === null || ! in_array($zone, timezone_identifiers_list(), true)) {
                throw ValidationException::withMessages(['invoice' => __('Set the language and time zone of this branch first.')]);
            }

            $moment = now();
            $issueDate = $moment->copy()->setTimezone($zone)->format('Y-m-d');
            $due = $invoice->due_date?->format('Y-m-d');
            if ($due === null) {
                $days = DB::table('branch_settings')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->value('invoice_due_days');
                $due = $days === null ? null : $moment->copy()->setTimezone($zone)->addDays((int) $days)->format('Y-m-d');
            } elseif ($due < $issueDate) {
                throw ValidationException::withMessages(['due_date' => __('The due date is before today. Change it before issuing.')]);
            }

            if (Schema::hasTable('discounts') && DB::table('discounts')->where('invoice_id', $invoiceId)->where('status', 'requested')->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['invoice' => __('Approve or reject the requested discount before issuing.')]);
            }

            $this->requireMatchingLines($invoice, $issueDate);

            try {
                $number = $this->numbers->allocate((int) $branch->clinic_id, (int) $branch->getKey(), DocumentType::Invoice, $moment, $actor);
            } catch (DomainException|OverflowException) {
                throw ValidationException::withMessages(['invoice' => __('No invoice number is available. Check the document numbering of this branch.')]);
            }

            $now = $this->now();
            $invoice->forceFill([
                'status' => InvoiceStatus::Issued, 'invoice_no' => $number, 'issue_date' => $issueDate, 'due_date' => $due,
                'issued_by' => $actor->getKey(), 'issued_at' => $now, 'issue_locale_code' => $locale, 'issue_time_zone' => $zone, 'updated_at' => $now,
            ]);
            $this->save($invoice);
            $this->event($actor, $invoice, InvoiceStatus::Draft, InvoiceStatus::Issued);
            $this->record($actor, $invoice, 'issued', [
                'status' => [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value], 'invoice_no' => [null, $number],
                'due_date' => [null, $due],
            ]);

            return $invoice;
        }, 3);
    }

    /** A draft, or an issued invoice with nothing paid. The number is kept and never reused. */
    public function void(User $actor, ClinicBranch $branch, int $invoiceId, string $reason): Invoice
    {
        return DB::transaction(function () use ($actor, $branch, $invoiceId, $reason): Invoice {
            $branch = $this->authorize($actor, $branch, 'void');
            $invoice = $this->scope($branch)->lockForUpdate()->findOrFail($invoiceId);
            $from = $invoice->status;
            if (! $from->canMoveTo(InvoiceStatus::Void)
                || DB::table('payment_allocations')->where('clinic_id', $branch->clinic_id)->where('invoice_id', $invoiceId)->exists()) {
                throw ValidationException::withMessages(['invoice' => __('Only a draft or an unpaid issued invoice can be voided.')]);
            }
            if (DB::table('patient_credit_notes')->where('clinic_id', $branch->clinic_id)->where('invoice_id', $invoiceId)->where('status', '<>', 'cancelled')->exists()) {
                throw ValidationException::withMessages(['invoice' => __('Cancel the credit notes of this invoice before voiding it.')]);
            }
            $invoice->forceFill(['status' => InvoiceStatus::Void, 'updated_at' => $this->now()]);
            $this->save($invoice);
            $this->event($actor, $invoice, $from, InvoiceStatus::Void, $reason);
            $this->record($actor, $invoice, 'voided', ['status' => [$from->value, InvoiceStatus::Void->value]]);

            return $invoice;
        }, 3);
    }

    /** An issued invoice has lines, its totals are their sums, and every taxed line's code applies on the issue date. */
    private function requireMatchingLines(Invoice $invoice, string $issueDate): void
    {
        $minor = (int) DB::table('currencies')->where('code', $invoice->currency_code)->value('minor_units');
        $totals = $this->calculator->totals((int) $invoice->getKey(), $minor);
        if ($totals['lines'] === 0) {
            throw ValidationException::withMessages(['invoice' => __('An invoice with no lines cannot be issued.')]);
        }
        unset($totals['lines']);
        foreach ($totals as $column => $total) {
            if ((string) $this->calculator->stored($invoice->getAttribute($column), $minor) !== $total) {
                throw ValidationException::withMessages(['invoice' => __('The invoice totals do not match its lines.')]);
            }
        }

        $country = (string) DB::table('clinic_legal_entities')->where('clinic_id', $invoice->clinic_id)->where('id', $invoice->legal_entity_id)->value('country_code');
        $used = DB::table('invoice_items')->where('invoice_id', $invoice->getKey())->whereNotNull('tax_code_id')->distinct()->pluck('tax_code_id')->all();
        if ($used !== [] && $this->calculator->taxCodes($country, $issueDate)->whereIn('id', $used)->count() !== count($used)) {
            throw ValidationException::withMessages(['invoice' => __('A tax code on a line no longer applies. Edit that line before issuing.')]);
        }
    }

    private function authorize(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        $this->policy->authorize($actor, $branch, $action);

        return $branch;
    }

    /** @return Builder<Invoice> */
    private function scope(ClinicBranch $branch): Builder
    {
        return Invoice::query()->where('invoices.clinic_id', $branch->clinic_id)->where('invoices.branch_id', $branch->getKey());
    }

    /** @return int The registered legal entity of a branch that is not closed. */
    private function requireOpenBranch(ClinicBranch $branch): int
    {
        if (! $this->openable($branch)) {
            throw ValidationException::withMessages(['invoice' => __('This branch has no registered legal entity for invoices.')]);
        }

        return (int) $branch->legal_entity_id;
    }

    /** A patient this branch may see and who is not merged into another record. A deceased patient may be billed. */
    private function requireBillablePatient(ClinicBranch $branch, int $patientId): int
    {
        $patient = $this->patients->clinicalPatients($branch)->whereKey($patientId)->lockForUpdate()->first();
        if (! $patient instanceof Patient || $patient->getRawOriginal('status') === PatientStatus::Merged->value) {
            throw ValidationException::withMessages(['patient_id' => __('Select a patient of this branch.')]);
        }

        return (int) $patient->getKey();
    }

    private function requireActiveCurrency(string $code): void
    {
        if (! DB::table('currencies')->where('code', $code)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['currency_code' => __('Select an active currency.')]);
        }
    }

    private function event(User $actor, Invoice $invoice, ?InvoiceStatus $from, InvoiceStatus $to, ?string $reason = null): void
    {
        try {
            DB::table('invoice_events')->insert([
                'clinic_id' => $invoice->clinic_id, 'invoice_id' => $invoice->getKey(), 'from_status' => $from?->value,
                'to_status' => $to->value, 'actor_id' => $actor->getKey(), 'occurred_at' => $this->now(), 'reason' => $reason,
            ]);
        } catch (QueryException) {
            // The original message carries the bound values, the void reason among them.
            throw new RuntimeException('Invoice event save failed.');
        }
    }

    private function save(Invoice $invoice): void
    {
        try {
            if (! $invoice->save()) {
                throw new RuntimeException('Invoice save failed.');
            }
        } catch (QueryException $error) {
            if (str_contains($error->getMessage(), 'UNIQUE constraint failed: invoices.clinic_id, invoices.invoice_no')) {
                throw ValidationException::withMessages(['invoice' => __('This invoice number is already used. Check the document numbering of this branch.')]);
            }
            // The original message carries the bound values, the notes among them.
            throw new RuntimeException('Invoice save failed.');
        }
    }

    private function now(): string
    {
        return now()->utc()->format('Y-m-d H:i:s');
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Never notes, amounts or the void reason. */
    private function record(User $actor, Invoice $invoice, string $event, array $changes): void
    {
        $eventId = $this->audit->record('invoice.'.$event, 'invoice', $invoice->getKey(), $actor, clinicId: (int) $invoice->clinic_id);
        $this->audit->recordChanges($eventId, ['branch_id' => [null, (string) $invoice->branch_id], ...$changes]);
    }
}
