<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryLotRequest;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Policies\InventoryLotPolicy;
use App\Services\Inventory\InventoryLots;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryLotController extends Controller
{
    public function __construct(private readonly InventoryLots $lots, private readonly InventoryLotPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $access = $this->policy->access($request->user(), $clinic);
        abort_if($access['view'] === [], 403);
        $locations = InventoryLots::locations($clinic, $access['view'])->orderBy('b.name')->orderBy('s.code')
            ->get(['s.id', 's.code', 's.name', 's.branch_id', 'b.name as branch', 'b.time_zone'])->keyBy('id');
        $q = $request->query('q');
        $location = filter_var($request->query('location'), FILTER_VALIDATE_INT);
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => $request->query('status') === 'archived' ? 'archived' : 'live',
            'location' => $location && $locations->has($location) ? (string) $location : '',
            'sort' => in_array($request->query('sort'), ['expiry_date', 'received_on', 'lot_code'], true) ? $request->query('sort') : 'lot_code',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];
        $query = InventoryLot::where('inventory_lots.clinic_id', $clinic->id)
            ->join('inventory_items as i', fn ($join) => $join->on('inventory_lots.item_id', '=', 'i.id')
                ->on('inventory_lots.clinic_id', '=', 'i.clinic_id'))
            ->select('inventory_lots.*', 'i.name as item_name', 'i.sku', 'i.expiry_tracking');
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($search) use ($term): void {
                foreach (['inventory_lots.lot_code', 'inventory_lots.manufacturer', 'i.sku', 'i.name'] as $column) {
                    $search->orWhereRaw("lower({$column}) LIKE ? ESCAPE '!'", [$term]);
                }
            });
        }
        if ($filters['location'] !== '') {
            $query->whereIn('inventory_lots.id', DB::table('inventory_lot_locations')->where('clinic_id', $clinic->id)
                ->where('stock_location_id', $location)->select('lot_id'));
        }
        $rows = $query->orderBy('inventory_lots.'.$filters['sort'], $filters['dir'])->orderBy('inventory_lots.id')
            ->paginate(25)->withQueryString();
        $links = DB::table('inventory_lot_locations')->where('clinic_id', $clinic->id)
            ->whereIn('lot_id', $rows->getCollection()->modelKeys())->get()->groupBy('lot_id');
        $choices = $locations->map(fn ($s) => [
            'id' => $s->id, 'name' => $s->name, 'code' => $s->code, 'branch' => $s->branch,
            'create' => in_array($s->branch_id, $access['create'], true),
            'update' => in_array($s->branch_id, $access['update'], true),
            'today' => now($s->time_zone)->toDateString(),
        ]);

        return Inertia::render('clinic/inventory-lots/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'abilities' => array_map(fn ($branches) => $branches !== [], $access),
            'filters' => $filters,
            'locations' => $choices->values(),
            'items' => $access['create'] === [] ? [] : InventoryItem::where('clinic_id', $clinic->id)
                ->where('lot_tracking', true)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku', 'expiry_tracking']),
            'lots' => $rows->through(function (InventoryLot $lot) use ($links, $choices, $access): array {
                $ids = $links->get($lot->id, collect())->pluck('stock_location_id')->all();
                $visible = $choices->only($ids);

                return [
                    ...$lot->only(['id', 'lot_code', 'sku', 'item_name', 'manufacturer', 'received_on', 'expiry_date']),
                    'expiry_tracking' => (bool) $lot->getAttribute('expiry_tracking'),
                    'location_ids' => $visible->keys()->values(),
                    'editable' => $access['update'] !== [] && count($ids) === $visible->count() && $visible->every(fn ($s) => $s['update']),
                ];
            }),
        ]);
    }

    public function store(InventoryLotRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->lots->save($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(InventoryLotRequest $request, Clinic $clinic, int $lot): RedirectResponse
    {
        $this->lots->save($request->user(), $clinic, $request->validated(), $lot);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $lot): RedirectResponse
    {
        $this->lots->archive($request->user(), $clinic, $lot);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $lot): RedirectResponse
    {
        $this->lots->restore($request->user(), $clinic, $lot);

        return back();
    }
}
