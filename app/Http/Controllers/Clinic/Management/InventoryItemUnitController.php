<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryItemUnitRequest;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItemTranslation;
use App\Models\Inventory\InventoryItemUnit;
use App\Models\Inventory\MeasurementUnitTranslation;
use App\Policies\InventoryItemTranslationPolicy;
use App\Policies\InventoryItemUnitPolicy;
use App\Services\Inventory\InventoryItemUnits;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Table 124, clinic portal. There is no hard delete: a row is archived and can be restored. */
class InventoryItemUnitController extends Controller
{
    private const SORTS = ['sku' => 'item.sku', 'name' => 'item.name', 'unit' => 'unit.name',
        'quantity' => 'inventory_item_units.base_units_per_unit', 'barcode' => 'inventory_item_units.barcode'];

    public function __construct(private readonly InventoryItemUnits $units, private readonly InventoryItemUnitPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $this->policy->authorize($request->user(), $clinic, 'view');

        $q = $request->query('q');
        $item = filter_var($request->query('item'), FILTER_VALIDATE_INT);
        $unit = $request->query('unit');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 160) : '',
            'item' => $item === false ? '' : (string) $item,
            'unit' => is_string($unit) ? mb_substr($unit, 0, 40) : '',
            'archived' => $request->query('archived') === 'yes' ? 'yes' : 'no',
            'sort' => is_string($sort) && isset(self::SORTS[$sort]) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $query = InventoryItemUnit::query()->where('inventory_item_units.clinic_id', $clinic->id)
            ->join('inventory_items as item', fn (JoinClause $join) => $join
                ->on('item.id', '=', 'inventory_item_units.item_id')->on('item.clinic_id', '=', 'inventory_item_units.clinic_id'))
            ->join('measurement_units as unit', 'unit.code', '=', 'inventory_item_units.unit_code')
            ->join('measurement_units as base', 'base.code', '=', 'item.base_unit_code')
            ->select('inventory_item_units.*', 'item.sku');
        $canTranslate = app(InventoryItemTranslationPolicy::class)->allows($request->user(), $clinic, 'view');
        $itemName = InventoryItemTranslation::joinDisplayName($query, $clinic, 'item', $canTranslate);
        $query->selectRaw("$itemName AS item_name");
        // Table 129: both units are named, and the unit sorted, in the reader's language.
        $unitName = MeasurementUnitTranslation::joinDisplayName($query, 'unit');
        $baseName = MeasurementUnitTranslation::joinDisplayName($query, 'base');
        $query->selectRaw("$unitName AS unit_name")->selectRaw("$baseName AS base_unit_name");
        if ($filters['archived'] === 'yes') {
            $query->onlyTrashed();
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(item.sku) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER($itemName) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(item.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(inventory_item_units.barcode) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['item'] !== '') {
            $query->where('inventory_item_units.item_id', (int) $filters['item']);
        }
        if ($filters['unit'] !== '') {
            $query->where('inventory_item_units.unit_code', $filters['unit']);
        }

        $items = DB::table('inventory_items as item')->join('measurement_units as base', 'base.code', '=', 'item.base_unit_code');
        $itemOption = InventoryItemTranslation::joinDisplayName($items, $clinic, 'item', $canTranslate);
        $itemBaseName = MeasurementUnitTranslation::joinDisplayName($items, 'base');
        $units = DB::table('measurement_units')->whereNull('measurement_units.deleted_at');
        $unitOption = MeasurementUnitTranslation::joinDisplayName($units, 'measurement_units');

        return Inertia::render('clinic/inventory-item-units/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user(), $clinic),
            'rows' => $query->orderBy(match ($filters['sort']) {
                'unit' => DB::raw($unitName),
                'name' => DB::raw($itemName),
                default => self::SORTS[$filters['sort']],
            }, $filters['dir'])->orderBy('inventory_item_units.id')
                ->paginate(25)->withQueryString()
                ->through(fn (InventoryItemUnit $row): array => [
                    ...$row->only(['id', 'item_id', 'unit_code', 'base_units_per_unit', 'barcode']),
                    'sku' => $row->getAttribute('sku'),
                    'item_name' => $row->getAttribute('item_name'),
                    'unit_name' => $row->getAttribute('unit_name'),
                    'base_unit_name' => $row->getAttribute('base_unit_name'),
                    'archived' => $row->trashed(),
                ]),
            'items' => $items->where('item.clinic_id', $clinic->id)->whereNull('item.deleted_at')->orderByRaw($itemOption)->orderBy('item.id')
                ->select('item.id', 'item.sku', 'item.base_unit_code')->selectRaw("$itemOption AS name, $itemBaseName AS base_unit_name")->get(),
            'units' => $units->select('measurement_units.code')->selectRaw("$unitOption AS name")
                ->orderByRaw($unitOption)->orderBy('measurement_units.code')->get(),
        ]);
    }

    public function store(InventoryItemUnitRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->units->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(InventoryItemUnitRequest $request, Clinic $clinic, int $itemUnit): RedirectResponse
    {
        $this->units->update($request->user(), $clinic, $itemUnit, $request->validated());

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $itemUnit): RedirectResponse
    {
        $this->units->archive($request->user(), $clinic, $itemUnit);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $itemUnit): RedirectResponse
    {
        $this->units->restore($request->user(), $clinic, $itemUnit);

        return back();
    }
}
