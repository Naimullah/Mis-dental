<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryItemRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategoryTranslation;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryItemTranslation;
use App\Models\Inventory\MeasurementUnitTranslation;
use App\Policies\InventoryItemPolicy;
use App\Policies\InventoryItemTranslationPolicy;
use App\Policies\InventoryItemUnitPolicy;
use App\Services\Inventory\InventoryItems;
use App\Services\Inventory\InventoryItemTranslations;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Table 123, clinic portal. There is no hard delete: an item is archived and can be restored. */
class InventoryItemController extends Controller
{
    public function __construct(private readonly InventoryItems $items, private readonly InventoryItemPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $this->policy->authorize($request->user(), $clinic, 'view');

        $q = $request->query('q');
        $category = filter_var($request->query('category'), FILTER_VALIDATE_INT);
        $unit = $request->query('unit');
        $lot = $request->query('lot');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'category' => $category === false ? '' : (string) $category,
            'unit' => is_string($unit) ? mb_substr($unit, 0, 40) : '',
            'lot' => in_array($lot, ['yes', 'no'], true) ? $lot : '',
            'status' => in_array($status, ['active', 'inactive', 'archived'], true) ? $status : 'all',
            'sort' => in_array($sort, ['sku', 'name', 'category', 'unit', 'is_active'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $query = InventoryItem::query()->where('inventory_items.clinic_id', $clinic->id)
            ->join('inventory_categories as category', fn (JoinClause $join) => $join
                ->on('category.id', '=', 'inventory_items.category_id')->on('category.clinic_id', '=', 'inventory_items.clinic_id'))
            ->join('measurement_units as unit', 'unit.code', '=', 'inventory_items.base_unit_code')
            ->select('inventory_items.*');
        $translationAbilities = app(InventoryItemTranslationPolicy::class)->abilities($request->user(), $clinic);
        $canTranslate = $translationAbilities['view'];
        $itemName = InventoryItemTranslation::joinDisplayName($query, $clinic, 'inventory_items', $canTranslate);
        $query->selectRaw("$itemName AS display_name");
        if ($canTranslate) {
            $query->selectRaw(InventoryItemTranslation::DESCRIPTION.' AS description');
        }
        // Table 129: the unit is shown, listed and sorted by its name in the reader's language.
        $unitName = MeasurementUnitTranslation::joinDisplayName($query, 'unit');
        $query->selectRaw("$unitName AS unit_name");
        // Table 128: the category is shown, listed and sorted by its name in the reader's language.
        $categoryName = InventoryCategoryTranslation::joinDisplayName($query, $clinic, 'category');
        $query->selectRaw("$categoryName AS category_name");
        // "All" means every current item; archived ones are listed only when asked for.
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('inventory_items.is_active', $filters['status'] === 'active');
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(inventory_items.sku) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(inventory_items.name) LIKE ? ESCAPE '!'", [$term])
                ->when($canTranslate, fn ($names) => $names->orWhereExists(fn ($found) => $found
                    ->from('inventory_item_translations as found')->where('found.clinic_id', $clinic->id)
                    ->whereColumn('found.item_id', 'inventory_items.id')->whereNull('found.deleted_at')
                    ->whereRaw("LOWER(found.display_name) LIKE ? ESCAPE '!'", [$term]))));
        }
        if ($filters['category'] !== '') {
            $query->where('inventory_items.category_id', (int) $filters['category']);
        }
        if ($filters['unit'] !== '') {
            $query->where('inventory_items.base_unit_code', $filters['unit']);
        }
        if ($filters['lot'] !== '') {
            $query->where('inventory_items.lot_tracking', $filters['lot'] === 'yes');
        }
        $column = ['sku' => 'inventory_items.sku', 'name' => DB::raw($itemName), 'category' => DB::raw($categoryName),
            'unit' => DB::raw($unitName), 'is_active' => 'inventory_items.is_active'][$filters['sort']];

        $categories = DB::table('inventory_categories')->where('inventory_categories.clinic_id', $clinic->id)
            ->whereNull('inventory_categories.deleted_at');
        $optionName = InventoryCategoryTranslation::joinDisplayName($categories, $clinic, 'inventory_categories');

        $units = DB::table('measurement_units')->whereNull('measurement_units.deleted_at');
        $unitOption = MeasurementUnitTranslation::joinDisplayName($units, 'measurement_units');

        $items = $query->orderBy($column, $filters['dir'])->orderBy('inventory_items.id')->paginate(25)->withQueryString();
        $languages = $canTranslate ? InventoryItemTranslations::languages($clinic->id)
            ->orderBy('locales.code')->get(['locales.code', 'locales.native_name', 'locales.text_direction']) : collect();
        $translations = $canTranslate ? DB::table('inventory_item_translations')->where('clinic_id', $clinic->id)
            ->whereIn('item_id', $items->getCollection()->modelKeys())->whereIn('locale_code', $languages->pluck('code'))
            ->get()->groupBy('item_id') : collect();

        return Inertia::render('clinic/inventory-items/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user(), $clinic),
            'viewUnits' => app(InventoryItemUnitPolicy::class)->allows($request->user(), $clinic, 'view'),
            'translationAbilities' => $translationAbilities,
            'languages' => $languages,
            'items' => $items
                ->through(fn (InventoryItem $item): array => [
                    ...$item->only(['id', 'sku', 'name', 'category_id', 'base_unit_code', 'lot_tracking', 'expiry_tracking', 'is_active']),
                    'display_name' => $item->getAttribute('display_name'),
                    'description' => $canTranslate ? $item->getAttribute('description') : null,
                    'translations' => $translations->get($item->id, collect())->map(fn ($row) => [
                        'locale_code' => $row->locale_code,
                        'state' => $row->deleted_at === null ? 'active' : 'archived',
                        'display_name' => $row->deleted_at === null ? $row->display_name : null,
                        'description' => $row->deleted_at === null ? $row->description : null,
                    ])->values(),
                    'category_name' => $item->getAttribute('category_name'),
                    'unit_name' => $item->getAttribute('unit_name'),
                    'archived' => $item->trashed(),
                ]),
            'categories' => $categories->select('inventory_categories.id', 'inventory_categories.is_active')
                ->selectRaw("$optionName AS name")->orderByRaw($optionName)->orderBy('inventory_categories.id')->get(),
            'units' => $units->select('measurement_units.code')->selectRaw("$unitOption AS name")
                ->orderByRaw($unitOption)->orderBy('measurement_units.code')->get(),
        ]);
    }

    public function store(InventoryItemRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->items->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(InventoryItemRequest $request, Clinic $clinic, int $item): RedirectResponse
    {
        $this->items->update($request->user(), $clinic, $item, $request->validated());

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $item): RedirectResponse
    {
        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $this->items->setActive($request->user(), $clinic, $item, $active);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $item): RedirectResponse
    {
        $this->items->archive($request->user(), $clinic, $item);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $item): RedirectResponse
    {
        $this->items->restore($request->user(), $clinic, $item);

        return back();
    }
}
