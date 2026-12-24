<?php

namespace App\Http\Controllers\Platform;

use App\Enums\MeasurementDimension;
use App\Http\Controllers\Controller;
use App\Http\Requests\MeasurementUnitRequest;
use App\Models\Inventory\MeasurementUnit;
use App\Policies\MeasurementUnitPolicy;
use App\Services\Inventory\MeasurementUnits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Table 122 measurement units. There is no delete: a unit is archived and can be restored. */
class MeasurementUnitController extends Controller
{
    public function __construct(private readonly MeasurementUnits $units, private readonly MeasurementUnitPolicy $policy) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request->user(), 'view');

        $q = $request->query('q');
        $dimension = $request->query('dimension');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'dimension' => is_string($dimension) && MeasurementDimension::tryFrom($dimension) !== null ? $dimension : '',
            'status' => in_array($status, ['active', 'archived'], true) ? $status : 'all',
            'sort' => in_array($sort, ['code', 'name', 'dimension', 'precision'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50, 100], true) ? $size : 25,
        ];

        $query = MeasurementUnit::withTrashed();
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['dimension'] !== '') {
            $query->where('dimension', $filters['dimension']);
        }
        if ($filters['status'] !== 'all') {
            $filters['status'] === 'archived' ? $query->whereNotNull('deleted_at') : $query->whereNull('deleted_at');
        }

        return Inertia::render('platform/master-data/measurement-units/index', [
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user()),
            'units' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('code')
                ->paginate($filters['per_page'])->withQueryString()
                ->through(fn (MeasurementUnit $unit): array => [
                    'code' => $unit->code, 'name' => $unit->name, 'dimension' => $unit->dimension,
                    'precision' => $unit->precision, 'archived' => $unit->trashed(),
                ]),
            'dimensions' => array_column(MeasurementDimension::cases(), 'value'),
        ]);
    }

    public function store(MeasurementUnitRequest $request): RedirectResponse
    {
        $this->units->create($request->validated());

        return $this->done(__('Unit added.'));
    }

    public function update(MeasurementUnitRequest $request, string $unit): RedirectResponse
    {
        $this->units->update($unit, $request->validated());

        return $this->done(__('Unit updated.'));
    }

    public function status(Request $request, string $unit): RedirectResponse
    {
        $this->policy->authorize($request->user(), 'update');
        $archived = (bool) $request->validate(['archived' => ['required', 'boolean']])['archived'];
        $this->units->setArchived($unit, $archived);

        return $this->done($archived ? __('Unit archived.') : __('Unit restored.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
