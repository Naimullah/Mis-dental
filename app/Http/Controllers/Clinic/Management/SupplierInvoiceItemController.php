<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierInvoiceItemRequest;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierInvoiceItem;
use App\Policies\SupplierInvoiceItemPolicy;
use App\Services\Inventory\SupplierInvoiceItems;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Bills are clinic-wide; a receipt line is shown by its receipt number, item, branch and quantities. */
final class SupplierInvoiceItemController extends Controller
{
    public function __construct(private readonly SupplierInvoiceItems $items, private readonly SupplierInvoiceItemPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $invoice): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $bill = SupplierInvoice::where('clinic_id', $clinic->id)->findOrFail($invoice);
        $q = $request->query('q');
        $filters = ['q' => is_string($q) ? mb_substr(trim($q), 0, 80) : ''];

        $query = SupplierInvoiceItem::query()->where('supplier_invoice_items.clinic_id', $clinic->id)
            ->where('supplier_invoice_items.supplier_invoice_id', $bill->id)
            ->join('goods_receipt_items as g', fn ($join) => $join->on('g.clinic_id', '=', 'supplier_invoice_items.clinic_id')
                ->on('g.id', '=', 'supplier_invoice_items.goods_receipt_item_id'))
            ->join('goods_receipts as r', fn ($join) => $join->on('r.clinic_id', '=', 'g.clinic_id')->on('r.id', '=', 'g.goods_receipt_id'))
            ->join('inventory_items as n', fn ($join) => $join->on('n.clinic_id', '=', 'supplier_invoice_items.clinic_id')
                ->on('n.id', '=', 'supplier_invoice_items.item_id'));
        if ($filters['q'] !== '') {
            $like = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(n.sku) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("lower(n.name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("lower(r.receipt_no) LIKE ? ESCAPE '!'", [$like]));
        }
        $page = $query->orderBy('supplier_invoice_items.id')
            ->paginate(25, ['supplier_invoice_items.*', 'r.receipt_no', 'r.status as receipt_status', 'n.sku', 'n.name as item_name', 'n.base_unit_code'])
            ->appends($filters);
        $page->through(fn (SupplierInvoiceItem $line): array => [
            ...$line->only(['id', 'goods_receipt_item_id', 'quantity', 'unit_price', 'line_amount']),
            'receipt_no' => $line->getAttribute('receipt_no'), 'posted' => $line->getAttribute('receipt_status') === 'posted',
            'sku' => $line->getAttribute('sku'), 'item' => $line->getAttribute('item_name'), 'unit' => $line->getAttribute('base_unit_code'),
        ]);

        $draft = $bill->status->value === 'draft';
        $create = $draft && $this->policy->allows($actor, $clinic, 'create');
        $update = $draft && $this->policy->allows($actor, $clinic, 'update');

        return Inertia::render('clinic/supplier-invoices/items', [
            'clinic' => $clinic->only(['id', 'name']),
            'invoice' => [
                ...$bill->only(['id', 'supplier_invoice_no', 'currency_code', 'total_amount']),
                'status' => $bill->status->value,
                'supplier' => DB::table('suppliers')->where(['id' => $bill->supplier_id, 'clinic_id' => $clinic->id])->value('legal_name'),
                'minor_units' => (int) DB::table('currencies')->where('code', $bill->currency_code)->value('minor_units'),
                'lines_total' => (string) $this->items->total($bill),
            ],
            'filters' => $filters,
            'items' => $page,
            'receiptLines' => $create ? $this->items->billable($bill) : [],
            'abilities' => ['create' => $create, 'update' => $update],
        ]);
    }

    public function store(SupplierInvoiceItemRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->items->create($request->user(), $clinic, $invoice, $request->validated());

        return back(303);
    }

    public function update(SupplierInvoiceItemRequest $request, Clinic $clinic, int $invoice, int $item): RedirectResponse
    {
        $this->items->update($request->user(), $clinic, $invoice, $item, $request->validated());

        return back(303);
    }

    public function destroy(Request $request, Clinic $clinic, int $invoice, int $item): RedirectResponse
    {
        $this->items->remove($request->user(), $clinic, $invoice, $item);

        return back(303);
    }
}
