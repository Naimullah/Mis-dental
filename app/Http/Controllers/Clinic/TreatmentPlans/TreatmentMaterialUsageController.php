<?php

namespace App\Http\Controllers\Clinic\TreatmentPlans;

use App\Enums\TreatmentMaterialUsageStatus;
use App\Http\Requests\TreatmentPlans\TreatmentMaterialUsageRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\TreatmentMaterialUsage;
use App\Policies\StockTransactionLinePolicy;
use App\Services\Inventory\InventoryLots;
use App\Services\Inventory\MaterialUsageAudit;
use App\Services\Inventory\TreatmentMaterialUsages;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class TreatmentMaterialUsageController
{
    public function __construct(private readonly TreatmentMaterialUsages $service, private readonly MaterialUsageAudit $audit) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $session): Response
    {
        abort_unless((int) $clinic === $branch->clinic_id, 404);
        [$record, $abilities] = $this->service->context($request->user(), $branch, $session);
        $edit = $abilities['editable'] && ($abilities['create'] || $abilities['update']);
        $sorts = ['id' => 'treatment_material_usages.id', 'sku' => 'i.sku', 'name' => 'i.name', 'quantity_base' => 'treatment_material_usages.quantity_base', 'unit_cost_snapshot' => 'treatment_material_usages.unit_cost_snapshot'];
        $q = $request->query('q');
        $sort = $request->query('sort');
        $status = $request->query('status');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, array_column(TreatmentMaterialUsageStatus::cases(), 'value'), true) ? $status : 'all',
            'sort' => is_string($sort) && isset($sorts[$sort]) ? $sort : 'id',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = $this->service->visible($record, $abilities)
            ->join('inventory_items as i', fn (JoinClause $j) => $j->on('i.clinic_id', '=', 'treatment_material_usages.clinic_id')
                ->on('i.id', '=', 'treatment_material_usages.item_id'))
            ->join('stock_locations as l', fn (JoinClause $j) => $j->on('l.clinic_id', '=', 'treatment_material_usages.clinic_id')
                ->on('l.id', '=', 'treatment_material_usages.stock_location_id')->where('l.branch_id', $branch->id))
            ->leftJoin('inventory_lots as b', fn (JoinClause $j) => $j->on('b.clinic_id', '=', 'i.clinic_id')
                ->on('b.id', '=', 'treatment_material_usages.lot_id')->on('b.item_id', '=', 'i.id'))
            ->leftJoin('session_procedures as p', fn (JoinClause $j) => $j->on('p.clinic_id', '=', 'i.clinic_id')
                ->on('p.id', '=', 'treatment_material_usages.procedure_id')->where('p.session_id', $session))
            ->select(['treatment_material_usages.*', 'i.name', 'i.sku', 'i.base_unit_code', 'l.name as location', 'b.lot_code', 'p.status as procedure_status']);
        if ($filters['status'] !== 'all') {
            $query->where('treatment_material_usages.status', $filters['status']);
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
            $query->orderByDesc('treatment_material_usages.id');
        }
        $rows = $query->paginate(25)->withQueryString();
        $currencies = $this->audit->currencies($branch->clinic_id, array_values($rows->getCollection()->pluck('id')->all()));
        $places = DB::table('currencies')->where('code', $branch->currency_code)->where('is_active', true)->value('minor_units');
        $rows->through(function (TreatmentMaterialUsage $row) use ($currencies, $branch, $places, $abilities): array {
            $money = $currencies[$row->id] ?? null;

            return [
                ...$row->only('id', 'item_id', 'lot_id', 'procedure_id', 'stock_location_id', 'quantity_base', 'unit_cost_snapshot',
                    'sku', 'name', 'lot_code', 'base_unit_code', 'location'),
                'status' => $row->status->value, 'posted_at' => $row->posted_at?->utc()->toIso8601String(),
                'currency' => $money['currency'] ?? null, 'total' => $money ? $row->total($money['places']) : null,
                'editable' => $abilities['update'] && $abilities['editable'] && $row->status === TreatmentMaterialUsageStatus::Draft
                    && $row->getAttribute('procedure_status') !== 'entered_in_error' && $money && $places !== null
                    && $money['currency'] === $branch->currency_code && $money['places'] === (int) $places,
            ];
        });
        Inertia::encryptHistory();

        $movement = app(StockTransactionLinePolicy::class)->abilities($request->user(), $branch->clinic, $branch);

        return Inertia::render('clinic/treatment-material-usages/index', [
            'movement' => $movement,
            'clinic' => $branch->clinic_id, 'branch' => $branch->only('id', 'name', 'currency_code'), 'session' => $session,
            'filters' => $filters, 'abilities' => $abilities, 'usages' => $rows,
            'items' => $edit ? InventoryItem::where('clinic_id', $branch->clinic_id)->where('is_active', true)
                ->when(! $abilities['lots'], fn ($q) => $q->where('lot_tracking', false))
                ->orderBy('sku')->get(['id', 'sku', 'name', 'base_unit_code', 'lot_tracking']) : [],
            'locations' => $edit ? InventoryLots::locations($branch->clinic, [$branch->id])->orderBy('s.name')->get(['s.id', 's.name']) : [],
            'procedures' => $edit && $abilities['procedures'] ? DB::table('session_procedures as p')
                ->join('clinic_services as c', fn (JoinClause $j) => $j->on('c.clinic_id', '=', 'p.clinic_id')->on('c.id', '=', 'p.clinic_service_id'))
                ->where('p.clinic_id', $branch->clinic_id)->where('p.session_id', $session)->whereIn('p.status', ['performed', 'signed'])
                ->orderBy('p.id')->get(['p.id', 'c.display_name as name']) : [],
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

    public function store(TreatmentMaterialUsageRequest $request, string $clinic, ClinicBranch $branch, int $session): RedirectResponse
    {
        $this->service->save($request->user(), $branch, $session, $request->validated());

        return back();
    }

    public function update(TreatmentMaterialUsageRequest $request, string $clinic, ClinicBranch $branch, int $session, int $usage): RedirectResponse
    {
        $this->service->save($request->user(), $branch, $session, $request->validated(), $usage);

        return back();
    }

    public function post(TreatmentMaterialUsageRequest $request, string $clinic, ClinicBranch $branch, int $session, int $usage): RedirectResponse
    {
        $this->service->post($request->user(), $branch, $session, $usage);

        return back();
    }

    public function reverse(TreatmentMaterialUsageRequest $request, string $clinic, ClinicBranch $branch, int $session, int $usage): RedirectResponse
    {
        $this->service->reverse($request->user(), $branch, $session, $usage, is_string($request->input('reason')) ? $request->input('reason') : '');

        return back();
    }
}
