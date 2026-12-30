<?php

namespace App\Services\Inventory;

use App\Enums\SupplierInvoiceStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierInvoiceItem;
use App\Models\Users\User;
use App\Policies\SupplierInvoiceItemPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The lines of one supplier bill, in the bill's currency. Each line bills part of a goods receipt line. Each write
 * locks the bill and records its audit entry in the same transaction. A unit price is never rounded; the line amount
 * is rounded half up to the currency's decimals. Removing a line of a draft deletes it; its values stay in the audit.
 */
final class SupplierInvoiceItems
{
    private const AUDITED = ['goods_receipt_item_id', 'item_id', 'quantity', 'unit_price', 'line_amount'];

    public function __construct(private readonly SupplierInvoiceItemPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data Validated by SupplierInvoiceItemRequest. */
    public function create(User $actor, Clinic $clinic, int $invoiceId, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $data): void {
            $invoice = $this->draft($clinic, $invoiceId);
            $source = $this->source($invoice, (int) $data['goods_receipt_item_id']);
            if ($this->lines($invoice)->where('goods_receipt_item_id', $source->id)->exists()) {
                $this->fail('goods_receipt_item_id', 'This receipt line is already on this invoice.');
            }
            $line = new SupplierInvoiceItem($data);
            $line->forceFill(['clinic_id' => $clinic->id, 'supplier_invoice_id' => $invoice->id,
                'goods_receipt_item_id' => (int) $source->id, 'item_id' => (int) $source->item_id]);
            $this->check($invoice, $line, (string) $source->quantity_base);
            $this->save($line);
            $this->record($actor, $line, 'created', $this->changes([], $this->snapshot($line)));
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $invoiceId, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $id, $data): void {
            $invoice = $this->draft($clinic, $invoiceId);
            $line = $this->line($invoice, $id);
            $source = $this->source($invoice, $line->goods_receipt_item_id);
            $before = $this->snapshot($line);
            $line->fill($data);
            $this->check($invoice, $line, (string) $source->quantity_base);
            if (! $line->isDirty()) {
                return;
            }
            $changes = $this->changes($before, $this->snapshot($line));
            $this->save($line);
            $this->record($actor, $line, 'updated', $changes);
        }, 3);
    }

    public function remove(User $actor, Clinic $clinic, int $invoiceId, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $invoiceId, $id): void {
            $line = $this->line($this->draft($clinic, $invoiceId), $id);
            $changes = $this->changes($this->snapshot($line), []);
            if (! $line->delete()) {
                throw new RuntimeException('Supplier invoice line removal cancelled.');
            }
            $this->record($actor, $line, 'removed', $changes);
        }, 3);
    }

    /**
     * Receipt lines this bill may charge: its supplier, its currency, not reversed. The open quantity is what no
     * other line of a standing bill has charged yet.
     *
     * @return Collection<int, array{id: int, item_id: int, receipt_no: string, posted: bool, branch: string, sku: string,
     *     item: string, unit: string, received: string, open_quantity: string, order_price: string}>
     */
    public function billable(SupplierInvoice $invoice, ?int $exceptLine = null): Collection
    {
        $billed = $this->billed($invoice->clinic_id, $exceptLine);

        return $this->receiptLines($invoice)
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'r.clinic_id')->on('b.id', '=', 'r.branch_id'))
            ->join('inventory_items as n', fn ($join) => $join->on('n.clinic_id', '=', 'g.clinic_id')->on('n.id', '=', 'g.item_id'))
            ->orderByDesc('r.id')->orderBy('g.id')
            ->get(['g.id', 'g.item_id', 'g.quantity_base', 'g.unit_cost_snapshot', 'r.receipt_no', 'r.status', 'b.name as branch',
                'n.sku', 'n.name', 'n.base_unit_code'])
            ->map(function (object $row) use ($billed): array {
                $open = BigDecimal::of((string) $row->quantity_base)->minus($billed[(int) $row->id] ?? BigDecimal::zero());

                return ['id' => (int) $row->id, 'item_id' => (int) $row->item_id, 'receipt_no' => (string) $row->receipt_no,
                    'posted' => $row->status === 'posted', 'branch' => (string) $row->branch, 'sku' => (string) $row->sku,
                    'item' => (string) $row->name, 'unit' => (string) $row->base_unit_code, 'received' => $this->fixed((string) $row->quantity_base),
                    'open_quantity' => $this->fixed((string) ($open->isNegative() ? BigDecimal::zero() : $open)),
                    'order_price' => $this->fixed((string) $row->unit_cost_snapshot)];
            })->values();
    }

    /** The sum of the bill's lines, at the currency's decimals. */
    public function total(SupplierInvoice $invoice): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->lines($invoice)->pluck('line_amount') as $amount) {
            $total = $total->plus((string) $amount);
        }

        return $total->toScale($this->decimals($invoice), RoundingMode::HalfUp);
    }

    /**
     * Why the bill cannot be approved, or null. The currency may have changed since a line was entered, so each line
     * is checked again. The caller holds the lock on the bill.
     */
    public function approvalProblem(SupplierInvoice $invoice): ?string
    {
        $lines = $this->lines($invoice)->get();
        if ($lines->isEmpty()) {
            return 'Add the invoice lines before approving it.';
        }
        $scale = $this->decimals($invoice);
        foreach ($lines as $line) {
            if (! $this->amount($line, $scale)->isEqualTo($line->line_amount)) {
                return 'A line does not fit the currency of this invoice. Edit the line and save it again.';
            }
        }
        if ($this->receiptLines($invoice)->whereIn('g.id', $lines->pluck('goods_receipt_item_id'))->where('r.status', 'posted')
            ->sharedLock()->count() !== $lines->count()) {
            return 'Every goods receipt on this invoice must be posted before it can be approved.';
        }

        return $this->total($invoice)->isEqualTo($invoice->total_amount) ? null : 'The lines must add up to the invoice total.';
    }

    private function receiptLines(SupplierInvoice $invoice): \Illuminate\Database\Query\Builder
    {
        return DB::table('goods_receipt_items as g')
            ->join('goods_receipts as r', fn ($join) => $join->on('r.clinic_id', '=', 'g.clinic_id')->on('r.id', '=', 'g.goods_receipt_id'))
            ->join('purchase_orders as p', fn ($join) => $join->on('p.clinic_id', '=', 'r.clinic_id')->on('p.id', '=', 'r.purchase_order_id'))
            ->where('g.clinic_id', $invoice->clinic_id)->where('r.supplier_id', $invoice->supplier_id)
            ->where('r.status', '!=', 'reversed')->where('p.currency_code', $invoice->currency_code);
    }

    /** @return array<int, BigDecimal> Quantity charged by standing bills, per receipt line. */
    private function billed(int $clinic, ?int $exceptLine): array
    {
        $totals = [];
        $rows = DB::table('supplier_invoice_items as i')
            ->join('supplier_invoices as v', fn ($join) => $join->on('v.clinic_id', '=', 'i.clinic_id')->on('v.id', '=', 'i.supplier_invoice_id'))
            ->where('i.clinic_id', $clinic)->where('v.status', '!=', 'void')
            ->when($exceptLine !== null, fn ($query) => $query->where('i.id', '!=', $exceptLine))
            ->get(['i.goods_receipt_item_id', 'i.quantity']);
        foreach ($rows as $row) {
            $id = (int) $row->goods_receipt_item_id;
            $totals[$id] = ($totals[$id] ?? BigDecimal::zero())->plus((string) $row->quantity);
        }

        return $totals;
    }

    private function source(SupplierInvoice $invoice, int $receiptLine): \stdClass
    {
        return $this->receiptLines($invoice)->where('g.id', $receiptLine)->sharedLock()->first(['g.id', 'g.item_id', 'g.quantity_base'])
            ?? $this->fail('goods_receipt_item_id', "Choose a received line of this invoice's supplier and currency.");
    }

    /** @return Builder<SupplierInvoiceItem> */
    private function lines(SupplierInvoice $invoice): Builder
    {
        return SupplierInvoiceItem::where(['clinic_id' => $invoice->clinic_id, 'supplier_invoice_id' => $invoice->id]);
    }

    private function draft(Clinic $clinic, int $id): SupplierInvoice
    {
        // Writes that bill the same receipt line from two invoices queue on the clinic.
        Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $invoice = SupplierInvoice::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
        if ($invoice->status !== SupplierInvoiceStatus::Draft) {
            $this->fail('invoice', 'Lines can change only while the invoice is a draft.');
        }

        return $invoice;
    }

    private function line(SupplierInvoice $invoice, int $id): SupplierInvoiceItem
    {
        return $this->lines($invoice)->lockForUpdate()->findOrFail($id);
    }

    /** @return int<0, max> */
    private function decimals(SupplierInvoice $invoice): int
    {
        return max(0, (int) DB::table('currencies')->where('code', $invoice->currency_code)->value('minor_units'));
    }

    private function fixed(string $value): string
    {
        return (string) BigDecimal::of($value)->toScale(4, RoundingMode::HalfUp);
    }

    /** @param int<0, max> $decimals */
    private function amount(SupplierInvoiceItem $line, int $decimals): BigDecimal
    {
        return BigDecimal::of($line->quantity)->multipliedBy($line->unit_price)->toScale($decimals, RoundingMode::HalfUp);
    }

    private function check(SupplierInvoice $invoice, SupplierInvoiceItem $line, string $received): void
    {
        $billed = $this->billed($invoice->clinic_id, $line->exists ? $line->id : null)[$line->goods_receipt_item_id] ?? BigDecimal::zero();
        if ($billed->plus($line->quantity)->isGreaterThan($received)) {
            $this->fail('quantity', 'Invoices cannot bill more than was received.');
        }
        $amount = $this->amount($line, $this->decimals($invoice));
        if ($amount->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('quantity', 'The line total is too large.');
        }
        $line->setAttribute('line_amount', (string) $amount);
    }

    private function save(SupplierInvoiceItem $line): void
    {
        $wanted = [$line->quantity, $line->unit_price, $line->line_amount];
        if (! $line->save()) {
            throw new RuntimeException('Supplier invoice line write cancelled.');
        }
        // Refuse silent precision loss on SQLite's numeric storage.
        $stored = SupplierInvoiceItem::where('clinic_id', $line->clinic_id)->findOrFail($line->id);
        if ([$stored->quantity, $stored->unit_price, $stored->line_amount] !== $wanted) {
            $this->fail('unit_price', 'This price cannot be stored exactly.');
        }
    }

    /** @return array<string, string> */
    private function snapshot(SupplierInvoiceItem $line): array
    {
        $values = [];
        foreach (self::AUDITED as $field) {
            $values[$field] = (string) $line->getAttribute($field);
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
    private function record(User $actor, SupplierInvoiceItem $line, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.supplier_invoice_item_'.$event, 'supplier_invoice_item', $line->id, $actor, clinicId: $line->clinic_id);
        if ($changes !== []) {
            $this->audit->recordChanges($log, $changes);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
