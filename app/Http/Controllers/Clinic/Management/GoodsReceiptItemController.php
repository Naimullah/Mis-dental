<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\GoodsReceiptStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\GoodsReceiptItemRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\PurchaseOrderItem;
use App\Policies\GoodsReceiptItemPolicy;
use App\Services\Inventory\GoodsReceiptItems;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GoodsReceiptItemController extends Controller
{
    public function __construct(private readonly GoodsReceiptItems $lines, private readonly GoodsReceiptItemPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, int $receipt): Response
    {
        $abilities = $this->policy->abilities($request->user(), $clinic, $branch);
        abort_unless($abilities['view'], 403);
        $parent = GoodsReceipt::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)->findOrFail($receipt);
        $draft = $parent->status === GoodsReceiptStatus::Draft;
        $q = $request->query('q');
        $sort = $request->query('sort');
        $sorts = ['sku' => 'i.sku', 'name' => 'i.name', 'quantity' => 'goods_receipt_items.quantity_base', 'id' => 'goods_receipt_items.id'];
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'sort' => is_string($sort) && isset($sorts[$sort]) ? $sort : 'id',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];
        $query = GoodsReceiptItem::where('goods_receipt_items.clinic_id', $clinic->id)->where('goods_receipt_items.goods_receipt_id', $parent->id)
            ->join('inventory_items as i', fn (JoinClause $join) => $join
                ->on('i.clinic_id', '=', 'goods_receipt_items.clinic_id')->on('i.id', '=', 'goods_receipt_items.item_id'))
            ->leftJoin('inventory_lots as t', fn (JoinClause $join) => $join
                ->on('t.clinic_id', '=', 'goods_receipt_items.clinic_id')->on('t.id', '=', 'goods_receipt_items.lot_id'))
            ->join('stock_locations as s', fn (JoinClause $join) => $join
                ->on('s.clinic_id', '=', 'goods_receipt_items.clinic_id')->on('s.id', '=', 'goods_receipt_items.stock_location_id'))
            ->select(['goods_receipt_items.*', 'i.sku', 'i.name', 'i.base_unit_code', 't.lot_code', 's.code as location_code', 's.name as location_name']);
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(i.sku) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(i.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(t.lot_code) LIKE ? ESCAPE '!'", [$term]));
        }
        $editable = $draft && ($abilities['create'] || $abilities['update']);
        $ordered = $editable ? PurchaseOrderItem::where('purchase_order_items.clinic_id', $clinic->id)
            ->where('purchase_order_id', $parent->purchase_order_id)
            ->join('inventory_items as i', fn (JoinClause $join) => $join
                ->on('i.clinic_id', '=', 'purchase_order_items.clinic_id')->on('i.id', '=', 'purchase_order_items.item_id'))
            ->orderBy('i.sku')->orderBy('purchase_order_items.id')
            ->get(['purchase_order_items.id', 'purchase_order_items.item_id', 'purchase_order_items.quantity',
                'i.sku', 'i.name', 'i.base_unit_code', 'i.lot_tracking']) : collect();

        return Inertia::render('clinic/goods-receipt-items/index', [
            'clinic' => $clinic->only('id', 'name'), 'branch' => $branch->only('id', 'name'),
            'receipt' => [...$parent->only('id', 'receipt_no'), 'draft' => $draft],
            'filters' => $filters, 'abilities' => $abilities,
            'orderLines' => $ordered->map(fn (PurchaseOrderItem $line): array => [
                ...$line->only('id', 'item_id', 'sku', 'name', 'base_unit_code', 'quantity'),
                'lot_tracking' => (bool) $line->getAttribute('lot_tracking'),
            ])->all(),
            'lots' => $editable ? InventoryLot::where('clinic_id', $clinic->id)->whereIn('item_id', $ordered->pluck('item_id'))
                ->where(fn ($expiry) => $expiry->whereNull('expiry_date')->orWhere('expiry_date', '>=', $this->lines->today($branch)))
                ->orderBy('lot_code')->get(['id', 'item_id', 'lot_code', 'expiry_date']) : [],
            'locations' => $editable ? $this->lines->locations($clinic, $branch)->orderBy('code')->get(['id', 'code', 'name']) : [],
            'lines' => $query->orderBy($sorts[$filters['sort']], $filters['dir'])->orderBy('goods_receipt_items.id')
                ->paginate(25)->withQueryString()->through(fn (GoodsReceiptItem $line): array => $line->only(
                    'id', 'purchase_order_item_id', 'lot_id', 'stock_location_id', 'quantity_base', 'unit_cost_snapshot',
                    'sku', 'name', 'base_unit_code', 'lot_code', 'location_code', 'location_name')),
        ]);
    }

    public function store(GoodsReceiptItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $receipt): RedirectResponse
    {
        $this->lines->save($request->user(), $clinic, $branch, $receipt, $request->validated());

        return back();
    }

    public function update(GoodsReceiptItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $receipt, int $line): RedirectResponse
    {
        $this->lines->save($request->user(), $clinic, $branch, $receipt, $request->validated(), $line);

        return back();
    }

    public function destroy(GoodsReceiptItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $receipt, int $line): RedirectResponse
    {
        $this->lines->remove($request->user(), $clinic, $branch, $receipt, $line);

        return back();
    }
}
