<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryInvoiceStatus;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryInvoiceItem;
use App\Models\Users\User;
use App\Policies\LaboratoryInvoicePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes for a clinic's laboratory bills. Each change and its audit record share one transaction.
 * Approving records what is owed to the laboratory; it posts no journal entry.
 */
final class LaboratoryInvoices
{
    private const AUDITED = ['laboratory_id', 'invoice_no', 'issued_on', 'currency_code', 'total_amount', 'status'];

    public function __construct(private readonly LaboratoryInvoicePolicy $policy, private readonly LaboratoryInvoiceItems $items,
        private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): LaboratoryInvoice
    {
        $this->policy->authorize($actor, $clinic, 'create');

        return DB::transaction(function () use ($actor, $clinic, $data): LaboratoryInvoice {
            $invoice = new LaboratoryInvoice($data);
            $invoice->forceFill(['clinic_id' => $clinic->id, 'created_by' => $actor->id,
                'created_at' => now()->utc()->format('Y-m-d H:i:s')]);
            $this->check($clinic, $invoice);
            $this->save($invoice);
            $this->record($actor, $invoice, 'created', []);

            return $invoice;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $invoice = $this->locked($clinic, $id);
            if ($invoice->status !== LaboratoryInvoiceStatus::Draft) {
                $this->fail('invoice', 'Only a draft invoice can be edited.');
            }
            $before = $this->snapshot($invoice);
            $invoice->fill($data);
            // Its lines point at cases of the laboratory, so a bill with lines keeps that laboratory.
            if ($invoice->isDirty('laboratory_id')
                && LaboratoryInvoiceItem::where(['clinic_id' => $clinic->id, 'laboratory_invoice_id' => $invoice->id])->exists()) {
                $this->fail('laboratory_id', 'Remove the invoice lines before changing its laboratory.');
            }
            $this->check($clinic, $invoice);
            if ($before !== $this->snapshot($invoice)) {
                $this->save($invoice);
                $this->record($actor, $invoice, 'updated', $before);
            }
        });
    }

    public function approve(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'approve');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $invoice = $this->locked($clinic, $id);
            $before = $this->snapshot($invoice);
            $invoice->status = $this->next($invoice, 'approve');
            $invoice->approved_by = $actor->id;
            // The currency may have been retired or its precision changed since the draft was saved.
            $this->checkAmount($invoice);
            if (($problem = $this->items->approvalProblem($invoice)) !== null) {
                $this->fail('invoice', $problem);
            }
            $this->save($invoice);
            $this->record($actor, $invoice, 'approved', $before);
        });
    }

    public function void(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->policy->authorize($actor, $clinic, 'void');
        DB::transaction(function () use ($actor, $clinic, $id, $reason): void {
            $invoice = $this->locked($clinic, $id);
            $before = $this->snapshot($invoice);
            $invoice->status = $this->next($invoice, 'void');
            $this->save($invoice);
            $this->record($actor, $invoice, 'voided', $before, $reason);
        });
    }

    /** The latest date it is today in any of the clinic's branches; a bill cannot be dated after it. */
    public function today(Clinic $clinic): string
    {
        $dates = [now()->utc()->toDateString()];
        foreach (DB::table('clinic_branches')->where('clinic_id', $clinic->id)->distinct()->pluck('time_zone') as $zone) {
            try {
                $dates[] = now(new DateTimeZone((string) $zone))->toDateString();
            } catch (Throwable) {
                continue;
            }
        }

        return max($dates);
    }

    private function next(LaboratoryInvoice $invoice, string $action): LaboratoryInvoiceStatus
    {
        return $invoice->status->transition($action) ?? $this->fail('invoice', 'This invoice status change is not allowed.');
    }

    private function locked(Clinic $clinic, int $id): LaboratoryInvoice
    {
        return LaboratoryInvoice::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function check(Clinic $clinic, LaboratoryInvoice $invoice): void
    {
        // An inactive laboratory can still send a late bill; an archived one cannot be chosen.
        $laboratory = DB::table('dental_laboratories')->where(['id' => $invoice->laboratory_id, 'clinic_id' => $clinic->id])
            ->whereNull('deleted_at')->sharedLock()->first();
        if ($laboratory === null) {
            $this->fail('laboratory_id', 'Choose a laboratory of this clinic.');
        }
        if ($invoice->issued_on > $this->today($clinic)) {
            $this->fail('issued_on', 'The invoice date cannot be in the future.');
        }
        $this->checkAmount($invoice);
    }

    private function checkAmount(LaboratoryInvoice $invoice): void
    {
        $scale = DB::table('currencies')->where(['code' => $invoice->currency_code, 'is_active' => true])->sharedLock()->value('minor_units');
        if ($scale === null) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
        $amount = BigDecimal::of($invoice->total_amount);
        if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('total_amount', 'Enter an amount greater than zero.');
        }
        // Refused, not rounded: the total must match the laboratory's own bill.
        if ($amount->strippedOfTrailingZeros()->getScale() > (int) $scale) {
            $this->fail('total_amount', 'The amount has more decimals than this currency allows.');
        }
    }

    private function save(LaboratoryInvoice $invoice): void
    {
        $expected = $invoice->total_amount;
        try {
            if (! $invoice->save()) {
                throw new \RuntimeException('Laboratory invoice write cancelled.');
            }
        } catch (UniqueConstraintViolationException) {
            $this->duplicate();
        } catch (QueryException $exception) {
            // SQLite raises the replace guard before the unique index.
            if (str_contains((string) $exception->getPrevious()?->getMessage(), 'UNIQUE constraint failed')) {
                $this->duplicate();
            }
            throw $exception;
        }
        // Refuse silent precision loss in SQLite's numeric storage.
        if (LaboratoryInvoice::where('clinic_id', $invoice->clinic_id)->findOrFail($invoice->id)->total_amount !== $expected) {
            $this->fail('total_amount', 'This amount cannot be stored exactly.');
        }
    }

    private function duplicate(): never
    {
        $this->fail('invoice_no', 'This laboratory already has an invoice with this number.');
    }

    /** @return array<string, string> */
    private function snapshot(LaboratoryInvoice $invoice): array
    {
        $values = [];
        foreach (self::AUDITED as $key) {
            $value = $invoice->getAttribute($key);
            $values[$key] = $value instanceof LaboratoryInvoiceStatus ? $value->value : (string) $value;
        }

        return $values;
    }

    /** @param array<string, string> $before */
    private function record(User $actor, LaboratoryInvoice $invoice, string $event, array $before, ?string $reason = null): void
    {
        $log = $this->audit->record('clinic.laboratory_invoice_'.$event, 'laboratory_invoice', $invoice->id, $actor, clinicId: $invoice->clinic_id);
        $changes = [];
        foreach ($this->snapshot($invoice) as $key => $value) {
            $old = $before[$key] ?? null;
            if ($old === $value) {
                continue;
            }
            // The typed invoice number is noted as changed, never copied.
            $changes[$key] = $key === 'invoice_no' ? [null, 'changed'] : [$old, $value];
        }
        if ($reason !== null) {
            $changes['reason'] = [null, $reason];
        }
        $this->audit->recordChanges($log, $changes);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
