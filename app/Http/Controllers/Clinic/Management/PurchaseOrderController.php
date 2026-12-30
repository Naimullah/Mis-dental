<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseOrderRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Inventory\Supplier;
use App\Policies\PurchaseOrderItemPolicy;
use App\Policies\PurchaseOrderPolicy;
use App\Services\Inventory\PurchaseOrders;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PurchaseOrders $orders, private readonly PurchaseOrderPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, PurchaseOrderItemPolicy $lines): Response
    {
        $abilities = $this->policy->abilities($request->user(), $clinic, $branch);
        abort_unless($abilities['view'], 403);
        $abilities['lines'] = $lines->abilities($request->user(), $clinic, $branch)['view'];
        $abilities['approve'] = $abilities['approve'] && $abilities['lines'];
        $edit = $abilities['create'] || $abilities['update'];
        $status = $request->query('status');
        $sort = $request->query('sort');
        $q = $request->query('q');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['archived', ...array_column(PurchaseOrderStatus::cases(), 'value')], true) ? $status : 'all',
            'sort' => in_array($sort, ['po_no', 'ordered_at', 'status', 'currency_code'], true) ? $sort : 'ordered_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = PurchaseOrder::query()
            ->where('purchase_orders.clinic_id', $clinic->id)->where('purchase_orders.branch_id', $branch->id)
            ->leftJoin('suppliers as s', fn (JoinClause $join) => $join
                ->on('s.clinic_id', '=', 'purchase_orders.clinic_id')->on('s.id', '=', 'purchase_orders.supplier_id'))
            ->select(['purchase_orders.*', 's.legal_name as supplier']);
        if ($abilities['lines']) {
            $query->addSelect(['first_line' => PurchaseOrderItem::query()->select('id')
                ->where('clinic_id', $clinic->id)->whereColumn('purchase_order_id', 'purchase_orders.id')->limit(1)]);
        }
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('purchase_orders.status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(po_no) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(s.legal_name) LIKE ? ESCAPE '!'", [$term]));
        }

        return Inertia::render('clinic/purchase-orders/index', [
            'clinic' => $clinic->only('id', 'name'),
            'branch' => $branch->only('id', 'name', 'currency_code'),
            'abilities' => $abilities,
            'filters' => $filters,
            'suppliers' => $edit ? Supplier::where('clinic_id', $clinic->id)->where('status', 'active')
                ->orderBy('legal_name')->get(['id', 'legal_name']) : [],
            'currencies' => $edit ? DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code') : [],
            'orders' => $query->orderBy('purchase_orders.'.$filters['sort'], $filters['dir'])->orderByDesc('purchase_orders.id')
                ->paginate(25)->withQueryString()->through(fn (PurchaseOrder $order): array => [
                    ...$order->only('id', 'po_no', 'supplier_id', 'supplier', 'currency_code'),
                    'ordered_at' => $order->ordered_at->utc()->format('Y-m-d\TH:i:s'),
                    'status' => $order->status->value,
                    'has_lines' => $abilities['lines'] && $order->getAttribute('first_line') !== null,
                ]),
        ]);
    }

    public function store(PurchaseOrderRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->orders->save($request->user(), $clinic, $branch, $request->validated());

        return back();
    }

    public function update(PurchaseOrderRequest $request, Clinic $clinic, ClinicBranch $branch, int $order): RedirectResponse
    {
        $this->orders->save($request->user(), $clinic, $branch, $request->validated(), $order);

        return back();
    }

    public function approve(PurchaseOrderRequest $request, Clinic $clinic, ClinicBranch $branch, int $order): RedirectResponse
    {
        $this->orders->approve($request->user(), $clinic, $branch, $order);

        return back();
    }

    public function cancel(PurchaseOrderRequest $request, Clinic $clinic, ClinicBranch $branch, int $order): RedirectResponse
    {
        $this->orders->cancel($request->user(), $clinic, $branch, $order);

        return back();
    }

    public function archive(PurchaseOrderRequest $request, Clinic $clinic, ClinicBranch $branch, int $order): RedirectResponse
    {
        $this->orders->archive($request->user(), $clinic, $branch, $order);

        return back();
    }

    public function restore(PurchaseOrderRequest $request, Clinic $clinic, ClinicBranch $branch, int $order): RedirectResponse
    {
        $this->orders->restore($request->user(), $clinic, $branch, $order);

        return back();
    }
}
