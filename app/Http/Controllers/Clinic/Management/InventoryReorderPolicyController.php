<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\StockLocationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryReorderPolicyRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryItemTranslation;
use App\Models\Inventory\InventoryReorderPolicy;
use App\Models\Inventory\StockLocation;
use App\Policies\InventoryItemTranslationPolicy;
use App\Policies\InventoryReorderPolicyPolicy;
use App\Services\Inventory\InventoryReorderPolicies;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryReorderPolicyController extends Controller
{
    private const SORTS = [
        'item' => 'item.name',
        'location' => 'location.name',
        'minimum_quantity' => 'inventory_reorder_policies.minimum_quantity',
        'reorder_quantity' => 'inventory_reorder_policies.reorder_quantity',
        'status' => 'inventory_reorder_policies.is_active',
    ];

    public function __construct(private InventoryReorderPolicies $policies, private InventoryReorderPolicyPolicy $access) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $abilities = $this->access->abilities($request->user(), $clinic, $branch);
        abort_unless($abilities['view'], 403);
        $q = $request->query('q');
        $sort = $request->query('sort');
        $status = $request->query('status');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'sort' => is_string($sort) && isset(self::SORTS[$sort]) ? $sort : 'item',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'status' => in_array($status, ['active', 'inactive', 'archived'], true) ? $status : 'all',
        ];
        $query = InventoryReorderPolicy::where('inventory_reorder_policies.clinic_id', $clinic->id)
            ->join('inventory_items as item', fn (JoinClause $join) => $join
                ->on('item.clinic_id', '=', 'inventory_reorder_policies.clinic_id')
                ->on('item.id', '=', 'inventory_reorder_policies.item_id'))
            ->join('stock_locations as location', fn (JoinClause $join) => $join
                ->on('location.clinic_id', '=', 'inventory_reorder_policies.clinic_id')
                ->on('location.id', '=', 'inventory_reorder_policies.stock_location_id'))
            ->where('location.branch_id', $branch->id)
            ->select('inventory_reorder_policies.*', 'item.sku', 'item.base_unit_code',
                'location.name as location_name', 'location.code as location_code');
        $canTranslate = app(InventoryItemTranslationPolicy::class)->allows($request->user(), $clinic, 'view');
        $itemName = InventoryItemTranslation::joinDisplayName($query, $clinic, 'item', $canTranslate);
        $query->selectRaw("$itemName AS item_name");
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('inventory_reorder_policies.is_active', $filters['status'] === 'active');
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower($itemName) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(item.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(item.sku) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(location.name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(location.code) LIKE ? ESCAPE '!'", [$term]));
        }

        $items = InventoryItem::where('inventory_items.clinic_id', $clinic->id)
            ->join('measurement_units as unit', 'unit.code', '=', 'inventory_items.base_unit_code')
            ->where('inventory_items.is_active', true)->whereNull('unit.deleted_at');
        $itemOption = InventoryItemTranslation::joinDisplayName($items, $clinic, 'inventory_items', $canTranslate);

        return Inertia::render('clinic/inventory-reorder-policies/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name']),
            'abilities' => $abilities,
            'filters' => $filters,
            'policies' => $query->orderBy($filters['sort'] === 'item' ? DB::raw($itemName) : self::SORTS[$filters['sort']], $filters['dir'])->orderBy('inventory_reorder_policies.id')
                ->paginate(25)->appends($filters)->through(fn (InventoryReorderPolicy $policy) => [
                    ...$policy->only(['id', 'item_name', 'sku', 'base_unit_code', 'location_code', 'location_name', 'is_active', ...InventoryReorderPolicy::QUANTITIES]),
                    'archived' => $policy->trashed(),
                ]),
            'items' => $abilities['create'] ? $items->select('inventory_items.id', 'inventory_items.sku', 'inventory_items.base_unit_code', 'unit.precision')
                ->selectRaw("$itemOption AS name")->orderByRaw($itemOption)->orderBy('inventory_items.id')->get() : [],
            'locations' => $abilities['create'] ? StockLocation::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
                ->where('status', StockLocationStatus::Active)->orderBy('name')->get(['id', 'name', 'code']) : [],
        ]);
    }

    public function store(InventoryReorderPolicyRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->policies->create($request->user(), $clinic, $branch, $request->validated());

        return back();
    }

    public function update(InventoryReorderPolicyRequest $request, Clinic $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->update($request->user(), $clinic, $branch, $policy, $request->validated());

        return back();
    }

    public function activate(Request $request, Clinic $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->setActive($request->user(), $clinic, $branch, $policy, true);

        return back();
    }

    public function deactivate(Request $request, Clinic $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->setActive($request->user(), $clinic, $branch, $policy, false);

        return back();
    }

    public function archive(Request $request, Clinic $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->archive($request->user(), $clinic, $branch, $policy);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->restore($request->user(), $clinic, $branch, $policy);

        return back();
    }
}
