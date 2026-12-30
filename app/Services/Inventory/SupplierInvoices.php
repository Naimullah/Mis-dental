<?php

namespace App\Services\Inventory;

use App\Enums\SupplierInvoiceStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierInvoiceItem;
use App\Models\Users\User;
use App\Policies\SupplierInvoicePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes for a clinic's supplier bills. Each change and its audit record share one transaction.
 * Nothing posts a journal entry. Approval needs lines that map the whole bill to posted goods receipts.
 */
final class SupplierInvoices
{
    private const AUDITED = ['supplier_id', 'supplier_invoice_no', 'invoice_date', 'currency_code', 'total_amount', 'status'];

    public function __construct(private readonly SupplierInvoicePolicy $policy, private readonly SupplierInvoiceItems $items,
        private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): SupplierInvoice
    {
        $this->policy->authorize($actor, $clinic, 'create');

        return DB::transaction(function () use ($actor, $clinic, $data): SupplierInvoice {
            $invoice = new SupplierInvoice($data);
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
            if ($invoice->status !== SupplierInvoiceStatus::Draft) {
                $this->fail('invoice', 'Only a draft invoice can be edited.');
            }
            $before = $this->snapshot($invoice);
            $invoice->fill($data);
            // Its lines bill receipts of that supplier in that currency, so a bill with lines keeps both.
            foreach (['supplier_id', 'currency_code'] as $field) {
                if ($invoice->isDirty($field) && Schema::hasTable('supplier_invoice_items')
                    && SupplierInvoiceItem::where(['clinic_id' => $clinic->id, 'supplier_invoice_id' => $invoice->id])->exists()) {
                    $this->fail($field, 'Remove the invoice lines before changing this.');
                }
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
            // Line writes queue on the clinic too.
            Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $invoice = $this->locked($clinic, $id);
            $before = $this->snapshot($invoice);
            $invoice->status = $this->next($invoice, 'approve');
            $invoice->approved_by = $actor->id;
            // The currency may have been retired or its precision changed since the draft was saved.
            $this->checkAmount($invoice);
            $problem = Schema::hasTable('supplier_invoice_items') ? $this->items->approvalProblem($invoice)
                : 'Add the invoice lines before approving it.';
            if ($problem !== null) {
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

    private function next(SupplierInvoice $invoice, string $action): SupplierInvoiceStatus
    {
        return $invoice->status->transition($action) ?? $this->fail('invoice', 'This invoice status change is not allowed.');
    }

    private function locked(Clinic $clinic, int $id): SupplierInvoice
    {
        return SupplierInvoice::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function check(Clinic $clinic, SupplierInvoice $invoice): void
    {
        // An inactive supplier can still send a late bill; an archived one cannot be chosen.
        $supplier = DB::table('suppliers')->where(['id' => $invoice->supplier_id, 'clinic_id' => $clinic->id])
            ->whereNull('deleted_at')->sharedLock()->first();
        if ($supplier === null) {
            $this->fail('supplier_id', 'Choose a supplier of this clinic.');
        }
        if ($invoice->invoice_date > $this->today($clinic)) {
            $this->fail('invoice_date', 'The invoice date cannot be in the future.');
        }
        $this->checkAmount($invoice);
    }

    private function checkAmount(SupplierInvoice $invoice): void
    {
        $scale = DB::table('currencies')->where(['code' => $invoice->currency_code, 'is_active' => true])->sharedLock()->value('minor_units');
        if ($scale === null) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
        $amount = BigDecimal::of($invoice->total_amount);
        if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('total_amount', 'Enter an amount greater than zero.');
        }
        // Refused, not rounded: the total must match the supplier's own bill.
        if ($amount->strippedOfTrailingZeros()->getScale() > (int) $scale) {
            $this->fail('total_amount', 'The amount has more decimals than this currency allows.');
        }
    }

    private function save(SupplierInvoice $invoice): void
    {
        $expected = $invoice->total_amount;
        try {
            if (! $invoice->save()) {
                throw new \RuntimeException('Supplier invoice write cancelled.');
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
        if (SupplierInvoice::where('clinic_id', $invoice->clinic_id)->findOrFail($invoice->id)->total_amount !== $expected) {
            $this->fail('total_amount', 'This amount cannot be stored exactly.');
        }
    }

    private function duplicate(): never
    {
        $this->fail('supplier_invoice_no', 'This supplier already has an invoice with this number.');
    }

    /** @return array<string, string> */
    private function snapshot(SupplierInvoice $invoice): array
    {
        $values = [];
        foreach (self::AUDITED as $key) {
            $value = $invoice->getAttribute($key);
            $values[$key] = $value instanceof SupplierInvoiceStatus ? $value->value : (string) $value;
        }

        return $values;
    }

    /** @param array<string, string> $before */
    private function record(User $actor, SupplierInvoice $invoice, string $event, array $before, ?string $reason = null): void
    {
        $log = $this->audit->record('clinic.supplier_invoice_'.$event, 'supplier_invoice', $invoice->id, $actor, clinicId: $invoice->clinic_id);
        $changes = [];
        foreach ($this->snapshot($invoice) as $key => $value) {
            $old = $before[$key] ?? null;
            if ($old === $value) {
                continue;
            }
            // The typed invoice number is noted as changed, never copied.
            $changes[$key] = $key === 'supplier_invoice_no' ? [null, 'changed'] : [$old, $value];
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
