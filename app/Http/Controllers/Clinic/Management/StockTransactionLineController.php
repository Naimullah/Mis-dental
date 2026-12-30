<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Requests\StockTransactionLineRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockTransactionLine;
use App\Services\Inventory\InventoryLots;
use App\Services\Inventory\StockLineAudit;
use App\Services\Inventory\StockPosting;
use App\Services\Inventory\StockTransactionLines;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class StockTransactionLineController
{
    public function __construct(private readonly StockTransactionLines $service, private readonly StockLineAudit $audit) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, int $transaction): Response
    {
        [$record,$abilities] = $this->service->context($request->user(), $clinic, $branch, $transaction);
        $abilities['editable'] = $record->posted_at === null && $record->reversal_of_id === null;
        $edit = $abilities['editable'] && ($abilities['create'] || $abilities['update']);
        $sorts = ['id' => 'stock_transaction_lines.id', 'sku' => 'i.sku', 'name' => 'i.name', 'quantity_delta_base' => 'stock_transaction_lines.quantity_delta_base', 'unit_cost_snapshot' => 'stock_transaction_lines.unit_cost_snapshot'];
        $q = $request->query('q');
        $sort = $request->query('sort');
        $filter = $request->query('filter');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'filter' => in_array($filter, ['in', 'out'], true) ? $filter : 'all',
            'sort' => is_string($sort) && isset($sorts[$sort]) ? $sort : 'id',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = $this->service->rows($record)
            ->join('inventory_items as i', fn (JoinClause $j) => $j->on('i.clinic_id', '=', 'stock_transaction_lines.clinic_id')
                ->on('i.id', '=', 'stock_transaction_lines.item_id'))
            ->join('stock_locations as l', fn (JoinClause $j) => $j->on('l.clinic_id', '=', 'stock_transaction_lines.clinic_id')
                ->on('l.id', '=', 'stock_transaction_lines.stock_location_id')->where('l.branch_id', $branch->id))
            ->leftJoin('inventory_lots as b', fn (JoinClause $j) => $j->on('b.clinic_id', '=', 'i.clinic_id')
                ->on('b.id', '=', 'stock_transaction_lines.lot_id')->on('b.item_id', '=', 'i.id'))
            ->select(['stock_transaction_lines.*', 'i.name', 'i.sku', 'i.base_unit_code', 'l.name as location', 'b.lot_code']);
        if ($filters['filter'] !== 'all') {
            $query->where('quantity_delta_base', $filters['filter'] === 'in' ? '>' : '<', 0);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(i.sku) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(i.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(l.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(b.lot_code) LIKE ? ESCAPE '!'", [$term]));
        }
        $query->orderBy($sorts[$filters['sort']], $filters['dir']);
        if ($filters['sort'] !== 'id') {
            $query->orderByDesc('stock_transaction_lines.id');
        }
        $rows = $query->paginate(25)->withQueryString();
        $currencies = $this->audit->currencies($branch->clinic_id, array_values($rows->getCollection()->pluck('id')->all()));
        $places = DB::table('currencies')->where('code', $branch->currency_code)->where('is_active', true)->value('minor_units');
        $posting = app(StockPosting::class);
        $balances = $posting->balances($branch, $rows->getCollection()->all());
        $rows->through(function (StockTransactionLine $row) use ($currencies, $branch, $places, $abilities, $record, $balances, $posting): array {
            $money = $currencies[$row->id] ?? null;

            return [
                ...$row->only('id', 'item_id', 'lot_id', 'stock_location_id', 'quantity_delta_base', 'unit_cost_snapshot',
                    'sku', 'name', 'lot_code', 'base_unit_code', 'location'),
                'balance' => (string) $balances[$posting->key($row)],
                'posted_at' => $record->posted_at?->utc()->toIso8601String(),
                'currency' => $money['currency'] ?? null, 'total' => $money ? $row->total($money['places']) : null,
                'editable' => $abilities['update'] && $abilities['editable'] && $money && $places !== null
                    && $money['currency'] === $branch->currency_code && $money['places'] === (int) $places,
            ];
        });
        Inertia::encryptHistory();

        return Inertia::render('clinic/stock-transaction-lines/index', [
            'clinic' => $branch->clinic_id, 'branch' => $branch->only('id', 'name', 'currency_code'), 'header' => $record->only('id', 'transaction_no', 'posted_at', 'reversal_of_id'),
            'filters' => $filters, 'abilities' => $abilities, 'lines' => $rows,
            'items' => $edit ? InventoryItem::where('clinic_id', $branch->clinic_id)->where('is_active', true)
                ->when(! $abilities['lots'], fn ($q) => $q->where('lot_tracking', false))
                ->orderBy('sku')->get(['id', 'sku', 'name', 'base_unit_code', 'lot_tracking']) : [],
            'locations' => $edit ? InventoryLots::locations($branch->clinic, [$branch->id])->orderBy('s.name')->get(['s.id', 's.name']) : [],
            'lots' => $edit && $abilities['lots'] ? $this->lots($branch) : [],
        ]);
    }

    /** @return Collection<int,\stdClass> */
    private function lots(ClinicBranch $branch): Collection
    {
        $today = now($branch->time_zone)->toDateString();

        return InventoryLots::locations($branch->clinic, [$branch->id])
            ->join('inventory_lot_locations as a', fn (JoinClause $j) => $j->on('a.clinic_id', '=', 's.clinic_id')->on('a.stock_location_id', '=', 's.id'))
            ->join('inventory_lots as v', fn (JoinClause $j) => $j->on('v.clinic_id', '=', 'a.clinic_id')->on('v.id', '=', 'a.lot_id'))
            ->whereNull('v.deleted_at')->where(fn ($q) => $q->whereNull('v.expiry_date')->orWhere('v.expiry_date', '>=', $today))
            ->where(fn ($q) => $q->whereNull('v.received_on')->orWhere('v.received_on', '<=', $today))
            ->orderBy('v.lot_code')->get(['v.id', 'v.item_id', 'v.lot_code', 'a.stock_location_id']);
    }

    public function store(StockTransactionLineRequest $request, Clinic $clinic, ClinicBranch $branch, int $transaction): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, $branch, $transaction, $request->validated());

        return back();
    }

    public function update(StockTransactionLineRequest $request, Clinic $clinic, ClinicBranch $branch, int $transaction, int $line): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, $branch, $transaction, $request->validated(), $line);

        return back();
    }
}
