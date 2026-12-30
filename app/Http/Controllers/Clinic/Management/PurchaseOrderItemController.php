<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseOrderItemRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Policies\PurchaseOrderItemPolicy;
use App\Services\Inventory\PurchaseOrderItems;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PurchaseOrderItemController extends Controller
{
    public function __construct(private readonly PurchaseOrderItems $lines, private readonly PurchaseOrderItemPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, int $order): Response
    {
        $abilities = $this->policy->abilities($request->user(), $clinic, $branch);
        abort_unless($abilities['view'], 403);
        $parent = PurchaseOrder::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)->findOrFail($order);
        $draft = $parent->status === PurchaseOrderStatus::Draft;
        $minor = max(0, (int) DB::table('currencies')->where('code', $parent->currency_code)->value('minor_units'));
        $total = BigDecimal::zero()->toScale($minor);
        foreach ($parent->lines()->select(['quantity', 'unit_cost_snapshot'])->cursor() as $line) {
            $total = $total->plus($line->total($minor));
        }

        $q = $request->query('q');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => $request->query('status') === 'archived' ? 'archived' : 'active',
            'sort' => in_array($sort, ['sku', 'name', 'quantity', 'unit_cost_snapshot', 'expected_on'], true) ? $sort : 'expected_on',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];
        $query = $parent->lines()->join('inventory_items as i', fn (JoinClause $join) => $join
            ->on('i.clinic_id', '=', 'purchase_order_items.clinic_id')->on('i.id', '=', 'purchase_order_items.item_id'))
            ->select(['purchase_order_items.*', 'i.name', 'i.sku', 'i.base_unit_code']);
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(i.sku) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(i.name) LIKE ? ESCAPE '!'", [$term]));
        }

        return Inertia::render('clinic/purchase-order-items/index', [
            'clinic' => $clinic->only('id', 'name'), 'branch' => $branch->only('id', 'name'),
            'order' => [...$parent->only('id', 'po_no', 'currency_code'), 'draft' => $draft,
                'date' => $this->lines->orderDate($parent, $branch), 'total' => (string) $total],
            'filters' => $filters, 'abilities' => $abilities,
            'items' => $draft && $abilities['create'] ? InventoryItem::where('clinic_id', $clinic->id)
                ->where('is_active', true)->orderBy('sku')->get(['id', 'sku', 'name', 'base_unit_code']) : [],
            'lines' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('purchase_order_items.id')
                ->paginate(25)->withQueryString()->through(fn (PurchaseOrderItem $line): array => [
                    ...$line->only('id', 'item_id', 'sku', 'name', 'base_unit_code', 'quantity', 'unit_cost_snapshot', 'expected_on'),
                    'total' => (string) $line->total($minor),
                ]),
        ]);
    }

    public function store(PurchaseOrderItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $order): RedirectResponse
    {
        $this->lines->save($request->user(), $clinic, $branch, $order, $request->validated());

        return back();
    }

    public function update(PurchaseOrderItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $order, int $line): RedirectResponse
    {
        $this->lines->save($request->user(), $clinic, $branch, $order, $request->validated(), $line);

        return back();
    }

    public function archive(PurchaseOrderItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $order, int $line): RedirectResponse
    {
        $this->lines->archive($request->user(), $clinic, $branch, $order, $line);

        return back();
    }

    public function restore(PurchaseOrderItemRequest $request, Clinic $clinic, ClinicBranch $branch, int $order, int $line): RedirectResponse
    {
        $this->lines->restore($request->user(), $clinic, $branch, $order, $line);

        return back();
    }
}
