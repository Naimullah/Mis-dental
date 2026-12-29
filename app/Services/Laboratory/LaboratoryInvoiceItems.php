<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryInvoiceStatus;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryInvoiceItem;
use App\Models\Users\User;
use App\Policies\LaboratoryInvoiceItemPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The lines of one laboratory bill, in the bill's currency. Each write locks the bill and records its audit entry in
 * the same transaction. A unit cost is never rounded; the line total is rounded half up to the currency's decimals.
 * Removing a line of a draft deletes it, and its amounts stay in the audit record. The description is never copied there.
 */
final class LaboratoryInvoiceItems
{
    private const AUDITED = ['case_id', 'quantity', 'unit_cost', 'line_total'];

    public function __construct(private readonly LaboratoryInvoiceItemPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data Validated by LaboratoryInvoiceItemRequest. */
    public function create(User $actor, Clinic $clinic, int $invoiceId, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $data): void {
            $invoice = $this->draft($clinic, $invoiceId);
            $item = new LaboratoryInvoiceItem($data);
            $item->forceFill(['clinic_id' => $clinic->id, 'laboratory_invoice_id' => $invoice->id]);
            $this->check($invoice, $item);
            $this->save($item);
            $this->record($actor, $item, 'created', $this->changes([], $this->snapshot($item)));
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $invoiceId, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $id, $data): void {
            $invoice = $this->draft($clinic, $invoiceId);
            $item = $this->item($invoice, $id);
            $before = $this->snapshot($item);
            $item->fill($data);
            $this->check($invoice, $item);
            if (! $item->isDirty()) {
                return;
            }
            $changes = $this->changes($before, $this->snapshot($item));
            if ($item->isDirty('description')) {
                $changes['description'] = [null, 'changed'];
            }
            $this->save($item);
            $this->record($actor, $item, 'updated', $changes);
        }, 3);
    }

    public function remove(User $actor, Clinic $clinic, int $invoiceId, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $id): void {
            $item = $this->item($this->draft($clinic, $invoiceId), $id);
            $changes = $this->changes($this->snapshot($item), []);
            if (! $item->delete()) {
                throw new RuntimeException('Laboratory invoice line removal cancelled.');
            }
            $this->record($actor, $item, 'removed', $changes);
        }, 3);
    }

    /** The sum of the bill's lines, at the currency's decimals. */
    public function total(LaboratoryInvoice $invoice): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->lines($invoice)->pluck('line_total') as $amount) {
            $total = $total->plus((string) $amount);
        }

        return $total->toScale($this->decimals($invoice), RoundingMode::HalfUp);
    }

    /**
     * Why the bill cannot be approved, or null. The currency may have changed since a line was entered, so each line
     * is checked again. The caller holds the lock on the bill.
     */
    public function approvalProblem(LaboratoryInvoice $invoice): ?string
    {
        $lines = $this->lines($invoice)->get();
        if ($lines->isEmpty()) {
            return 'Add the invoice lines before approving it.';
        }
        $scale = $this->decimals($invoice);
        foreach ($lines as $line) {
            if ($this->scaleOf($line->unit_cost) > $scale || ! $this->lineTotal($line, $scale)->isEqualTo($line->line_total)) {
                return 'A line does not fit the currency of this invoice. Edit the line and save it again.';
            }
        }

        return $this->total($invoice)->isEqualTo($invoice->total_amount) ? null : 'The lines must add up to the invoice total.';
    }

    /** @return Builder<LaboratoryInvoiceItem> */
    private function lines(LaboratoryInvoice $invoice): Builder
    {
        return LaboratoryInvoiceItem::where(['clinic_id' => $invoice->clinic_id, 'laboratory_invoice_id' => $invoice->id]);
    }

    private function draft(Clinic $clinic, int $id): LaboratoryInvoice
    {
        $invoice = LaboratoryInvoice::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        if ($invoice->status !== LaboratoryInvoiceStatus::Draft) {
            $this->fail('invoice', 'Lines can change only while the invoice is a draft.');
        }

        return $invoice;
    }

    private function item(LaboratoryInvoice $invoice, int $id): LaboratoryInvoiceItem
    {
        return $this->lines($invoice)->lockForUpdate()->findOrFail($id);
    }

    /** @return int<0, max> */
    private function decimals(LaboratoryInvoice $invoice): int
    {
        return max(0, (int) DB::table('currencies')->where('code', $invoice->currency_code)->value('minor_units'));
    }

    private function scaleOf(string $amount): int
    {
        return strlen(rtrim(explode('.', $amount.'.')[1], '0'));
    }

    /** @param int<0, max> $decimals */
    private function lineTotal(LaboratoryInvoiceItem $item, int $decimals): BigDecimal
    {
        return BigDecimal::of($item->quantity)->multipliedBy($item->unit_cost)->toScale($decimals, RoundingMode::HalfUp);
    }

    private function check(LaboratoryInvoice $invoice, LaboratoryInvoiceItem $item): void
    {
        if (! DB::table('laboratory_cases')->where(['id' => $item->case_id, 'clinic_id' => $invoice->clinic_id,
            'laboratory_id' => $invoice->laboratory_id])->whereNotNull('sent_at')->sharedLock()->first()) {
            $this->fail('case_id', "Choose a case that was sent to this invoice's laboratory.");
        }
        $scale = $this->decimals($invoice);
        if ($this->scaleOf($item->unit_cost) > $scale) {
            $this->fail('unit_cost', 'This currency does not allow that many decimal places.');
        }
        $total = $this->lineTotal($item, $scale);
        if ($total->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('quantity', 'The line total is too large.');
        }
        $item->setAttribute('line_total', (string) $total);
    }

    private function save(LaboratoryInvoiceItem $item): void
    {
        $wanted = [$item->quantity, $item->unit_cost, $item->line_total];
        if (! $item->save()) {
            throw new RuntimeException('Laboratory invoice line write cancelled.');
        }
        // Refuse silent precision loss on SQLite's numeric storage.
        $stored = LaboratoryInvoiceItem::where('clinic_id', $item->clinic_id)->findOrFail($item->id);
        if ([$stored->quantity, $stored->unit_cost, $stored->line_total] !== $wanted) {
            $this->fail('unit_cost', 'This price cannot be stored exactly.');
        }
    }

    /** @return array<string, string> */
    private function snapshot(LaboratoryInvoiceItem $item): array
    {
        $values = [];
        foreach (self::AUDITED as $field) {
            $values[$field] = (string) $item->getAttribute($field);
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     * @return array<string, array{0: string|null, 1: string|null}>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];
        foreach (self::AUDITED as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$field] = [$before[$field] ?? null, $after[$field] ?? null];
            }
        }

        return $changes;
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, LaboratoryInvoiceItem $item, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.laboratory_invoice_item_'.$event, 'laboratory_invoice_item', $item->id, $actor, clinicId: $item->clinic_id);
        if ($changes !== []) {
            $this->audit->recordChanges($log, $changes);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
