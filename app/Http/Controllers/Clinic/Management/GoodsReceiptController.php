<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\GoodsReceiptStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\GoodsReceiptRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\GoodsReceipt;
use App\Policies\GoodsReceiptItemPolicy;
use App\Policies\GoodsReceiptPolicy;
use App\Policies\StockTransactionLinePolicy;
use App\Services\Inventory\GoodsReceipts;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GoodsReceiptController extends Controller
{
    public function __construct(private readonly GoodsReceipts $receipts, private readonly GoodsReceiptPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $abilities = $this->policy->abilities($request->user(), $clinic, $branch);
        abort_unless($abilities['view'], 403);
        $sorts = ['receipt_no' => 'goods_receipts.receipt_no', 'po_no' => 'p.po_no', 'status' => 'goods_receipts.status', 'received_at' => 'goods_receipts.received_at', 'id' => 'goods_receipts.id'];
        $sort = $request->query('sort');
        $q = $request->query('q');
        $status = $request->query('status');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, array_column(GoodsReceiptStatus::cases(), 'value'), true) ? $status : 'all',
            'sort' => is_string($sort) && isset($sorts[$sort]) ? $sort : 'id',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = GoodsReceipt::where('goods_receipts.clinic_id', $clinic->id)->where('goods_receipts.branch_id', $branch->id)
            ->join('purchase_orders as p', fn (JoinClause $join) => $join
                ->on('p.clinic_id', '=', 'goods_receipts.clinic_id')->on('p.branch_id', '=', 'goods_receipts.branch_id')
                ->on('p.id', '=', 'goods_receipts.purchase_order_id'))
            ->leftJoin('suppliers as s', fn (JoinClause $join) => $join
                ->on('s.clinic_id', '=', 'goods_receipts.clinic_id')->on('s.id', '=', 'goods_receipts.supplier_id'))
            ->select(['goods_receipts.*', 'p.po_no', 's.legal_name as supplier']);
        if ($filters['status'] !== 'all') {
            $query->where('goods_receipts.status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(goods_receipts.receipt_no) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(p.po_no) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(s.legal_name) LIKE ? ESCAPE '!'", [$term]));
        }
        $query->orderBy($sorts[$filters['sort']], $filters['dir']);
        if ($filters['sort'] !== 'id') {
            $query->orderByDesc('goods_receipts.id');
        }

        $movement = app(StockTransactionLinePolicy::class)->abilities($request->user(), $branch->clinic, $branch);
        $canSee = app(GoodsReceiptItemPolicy::class)->abilities($request->user(), $clinic, $branch)['view'];
        $movement['post'] = $movement['post'] && $canSee;
        $movement['reverse'] = $movement['reverse'] && $canSee;

        return Inertia::render('clinic/goods-receipts/index', [
            'movement' => $movement,
            'clinic' => $clinic->only('id', 'name'), 'branch' => $branch->only('id', 'name'),
            'abilities' => $abilities, 'filters' => $filters,
            'viewItems' => app(GoodsReceiptItemPolicy::class)->abilities($request->user(), $clinic, $branch)['view'],
            'orders' => $abilities['create'] ? $this->receipts->eligibleOrders($clinic, $branch)
                ->orderBy('po_no')->get(['id', 'po_no']) : [],
            'receipts' => $query->paginate(25)->withQueryString()->through(fn (GoodsReceipt $receipt) => [
                ...$receipt->only('id', 'receipt_no', 'po_no', 'supplier', 'received_by'),
                'status' => $receipt->status->value, 'received_at' => $receipt->received_at?->utc()->toIso8601String(),
            ]),
        ]);
    }

    public function store(GoodsReceiptRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->receipts->save($request->user(), $clinic, $branch, $request->validated('receipt_no'), $request->integer('purchase_order_id'));

        return back();
    }

    public function update(GoodsReceiptRequest $request, Clinic $clinic, ClinicBranch $branch, int $receipt): RedirectResponse
    {
        $this->receipts->save($request->user(), $clinic, $branch, $request->validated('receipt_no'), null, $receipt);

        return back();
    }

    public function post(GoodsReceiptRequest $request, Clinic $clinic, ClinicBranch $branch, int $receipt): RedirectResponse
    {
        $this->receipts->post($request->user(), $clinic, $branch, $receipt);

        return back();
    }

    public function reverse(GoodsReceiptRequest $request, Clinic $clinic, ClinicBranch $branch, int $receipt): RedirectResponse
    {
        $this->receipts->reverse($request->user(), $clinic, $branch, $receipt, is_string($request->input('reason')) ? $request->input('reason') : '');

        return back();
    }
}
