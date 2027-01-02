<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\StockTransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StockTransferRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\StockTransfer;
use App\Policies\StockTransferPolicy;
use App\Services\Inventory\StockTransfers;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class StockTransferController extends Controller
{
    public function __construct(private readonly StockTransfers $transfers, private readonly StockTransferPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $abilities = $this->policy->abilities($request->user(), $clinic, $branch);
        abort_unless($abilities['view'], 403);
        $status = $request->query('status');
        $direction = $request->query('direction');
        $sort = $request->query('sort');
        $q = $request->query('q');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['archived', ...array_column(StockTransferStatus::cases(), 'value')], true) ? $status : 'all',
            'direction' => in_array($direction, ['out', 'in'], true) ? $direction : 'all',
            'sort' => in_array($sort, ['id', 'transfer_no', 'status'], true) ? $sort : 'id',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = StockTransfer::query()->where('stock_transfers.clinic_id', $clinic->id);
        foreach (['source' => 'from_location_id', 'target' => 'to_location_id'] as $alias => $column) {
            $query->join("stock_locations as $alias", fn (JoinClause $join) => $join
                ->on("$alias.clinic_id", '=', 'stock_transfers.clinic_id')->on("$alias.id", '=', "stock_transfers.$column"))
                ->join("clinic_branches as {$alias}_branch", fn (JoinClause $join) => $join
                    ->on("{$alias}_branch.clinic_id", '=', "$alias.clinic_id")->on("{$alias}_branch.id", '=', "$alias.branch_id"));
        }
        // Only transfers that leave or reach this branch.
        $query->where(fn ($ends) => $ends->where('source.branch_id', $branch->id)->orWhere('target.branch_id', $branch->id))
            ->select(['stock_transfers.*', 'source.name as from_name', 'source.branch_id as from_branch_id', 'source_branch.name as from_branch',
                'target.name as to_name', 'target.branch_id as to_branch_id', 'target_branch.name as to_branch']);
        if ($filters['direction'] !== 'all') {
            $query->where(($filters['direction'] === 'out' ? 'source' : 'target').'.branch_id', $branch->id);
        }
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('stock_transfers.status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(transfer_no) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(source.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(target.name) LIKE ? ESCAPE '!'", [$term]));
        }

        $page = $query->orderBy('stock_transfers.'.$filters['sort'], $filters['dir'])->orderByDesc('stock_transfers.id')
            ->paginate(25)->withQueryString();
        $rights = app(\App\Policies\StockTransactionLinePolicy::class)->abilities($request->user(), $clinic, $branch);
        $abilities['post'] = $abilities['update'] && $rights['post'];
        $list = fn ($query) => $query
            ->join('inventory_items as i', fn ($j) => $j->on('i.clinic_id', 'l.clinic_id')->on('i.id', 'l.item_id'))
            ->leftJoin('inventory_lots as b', fn ($j) => $j->on('b.clinic_id', 'l.clinic_id')->on('b.id', 'l.lot_id'))
            ->where('l.clinic_id', $clinic->id)->orderBy('i.name')
            ->select(['l.item_id', 'i.name', 'i.base_unit_code'])->selectRaw('CAST(l.quantity_base AS TEXT) AS quantity')
            ->when($rights['lots'], fn ($q) => $q->addSelect('l.lot_id', 'b.lot_code'));
        $items = $list(DB::table('stock_transfer_items as l'))->whereIn('l.transfer_id', $page->getCollection()->pluck('id'))
            ->addSelect('l.transfer_id')->get()->groupBy('transfer_id');
        $outgoing = $page->getCollection()->filter(fn ($row) => $row->from_branch_id === $branch->id
            && $row->status === StockTransferStatus::Requested && ! $row->deleted_at)->pluck('from_location_id');
        $available = $abilities['update'] && $rights['view']
            ? $list(DB::table('stock_balances as l'))->whereIn('l.stock_location_id', $outgoing)
                ->where('l.quantity_base', '>', 0)->where('i.is_active', true)->whereNull('i.deleted_at')
                ->when(! $rights['lots'], fn ($q) => $q->whereNull('l.lot_id'))
                ->addSelect('l.stock_location_id')->get()->groupBy('stock_location_id')
            : collect();

        return Inertia::render('clinic/stock-transfers/index', [
            'clinic' => $clinic->only('id', 'name'),
            'branch' => $branch->only('id', 'name'),
            'abilities' => $abilities,
            'filters' => $filters,
            'locations' => $abilities['create'] || $abilities['update'] ? $this->locations($clinic, $branch) : [],
            'transfers' => $page->through(fn (StockTransfer $transfer): array => [
                    'items' => $items->get($transfer->id, []),
                    'available' => $available->get($transfer->from_location_id, []),
                    'incoming' => (int) $transfer->getAttribute('to_branch_id') === (int) $branch->id,
                    ...$transfer->only('id', 'transfer_no', 'from_location_id', 'to_location_id'),
                    'status' => $transfer->status->value,
                    'from' => $transfer->getAttribute('from_name'), 'from_branch' => $transfer->getAttribute('from_branch'),
                    'to' => $transfer->getAttribute('to_name'), 'to_branch' => $transfer->getAttribute('to_branch'),
                    'outgoing' => (int) $transfer->getAttribute('from_branch_id') === (int) $branch->id,
                ]),
        ]);
    }

    /**
     * Active locations of the clinic's active branches, this branch's first.
     *
     * @return list<array{id:int,name:string,branch:string,own:bool}>
     */
    private function locations(Clinic $clinic, ClinicBranch $branch): array
    {
        return array_values(DB::table('stock_locations as l')
            ->join('clinic_branches as b', fn (JoinClause $join) => $join->on('b.clinic_id', '=', 'l.clinic_id')->on('b.id', '=', 'l.branch_id'))
            ->where(['l.clinic_id' => $clinic->id, 'l.status' => 'active', 'b.status' => 'active'])->whereNull('l.deleted_at')
            ->orderByRaw('CASE WHEN l.branch_id = ? THEN 0 ELSE 1 END', [$branch->id])->orderBy('b.name')->orderBy('l.name')->orderBy('l.id')
            ->get(['l.id', 'l.name', 'l.branch_id', 'b.name as branch'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name, 'branch' => $row->branch,
                'own' => (int) $row->branch_id === (int) $branch->id])->all());
    }

    public function store(StockTransferRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->transfers->save($request->user(), $clinic, $branch, $request->validated());

        return back(303);
    }

    public function update(StockTransferRequest $request, Clinic $clinic, ClinicBranch $branch, int $transfer): RedirectResponse
    {
        $this->transfers->save($request->user(), $clinic, $branch, $request->validated(), $transfer);

        return back(303);
    }

    public function addItem(Request $request, Clinic $clinic, ClinicBranch $branch, int $transfer): RedirectResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'min:1'],
            'lot_id' => ['nullable', 'integer', 'min:1'],
            'quantity_base' => ['required', 'regex:/\A\d{1,14}(\.\d{1,4})?\z/'],
        ]);
        $this->transfers->addItem($request->user(), $clinic, $branch, $transfer, $data);

        return back(303);
    }

    public function move(Request $request, Clinic $clinic, ClinicBranch $branch, int $transfer, string $movement): RedirectResponse
    {
        $this->transfers->move($request->user(), $clinic, $branch, $transfer, $movement === 'receive');

        return back(303);
    }

    public function approve(StockTransferRequest $request, Clinic $clinic, ClinicBranch $branch, int $transfer): RedirectResponse
    {
        $this->transfers->approve($request->user(), $clinic, $branch, $transfer);

        return back(303);
    }

    public function cancel(StockTransferRequest $request, Clinic $clinic, ClinicBranch $branch, int $transfer): RedirectResponse
    {
        $this->transfers->cancel($request->user(), $clinic, $branch, $transfer);

        return back(303);
    }

    public function archive(StockTransferRequest $request, Clinic $clinic, ClinicBranch $branch, int $transfer): RedirectResponse
    {
        $this->transfers->archive($request->user(), $clinic, $branch, $transfer);

        return back(303);
    }

    public function restore(StockTransferRequest $request, Clinic $clinic, ClinicBranch $branch, int $transfer): RedirectResponse
    {
        $this->transfers->restore($request->user(), $clinic, $branch, $transfer);

        return back(303);
    }
}
