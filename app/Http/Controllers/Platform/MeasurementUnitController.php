<?php

namespace App\Http\Controllers\Platform;

use App\Enums\MeasurementDimension;
use App\Http\Controllers\Controller;
use App\Http\Requests\MeasurementUnitRequest;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\MeasurementUnitTranslation;
use App\Policies\MeasurementUnitPolicy;
use App\Services\Inventory\MeasurementUnits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        // Table 129: units are shown, searched and sorted by their name in the reader's language.
        $display = MeasurementUnitTranslation::joinDisplayName($query, 'measurement_units');
        $query->select('measurement_units.*')->selectRaw("$display AS display_name");
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereExists(fn ($found) => $found->from('measurement_unit_translations as found')
                    ->whereColumn('found.unit_code', 'measurement_units.code')->whereNull('found.deleted_at')
                    ->where(fn ($text) => $text->whereRaw("LOWER(found.display_name) LIKE ? ESCAPE '!'", [$term])
                        ->orWhereRaw("LOWER(found.short_label) LIKE ? ESCAPE '!'", [$term]))));
        }
        if ($filters['dimension'] !== '') {
            $query->where('dimension', $filters['dimension']);
        }
        if ($filters['status'] !== 'all') {
            $filters['status'] === 'archived' ? $query->whereNotNull('measurement_units.deleted_at') : $query->whereNull('measurement_units.deleted_at');
        }

        $units = $query->orderBy($filters['sort'] === 'name' ? DB::raw($display) : $filters['sort'], $filters['dir'])->orderBy('code')
            ->paginate($filters['per_page'])->withQueryString();
        $translations = MeasurementUnitTranslation::query()->whereIn('unit_code', $units->getCollection()->modelKeys())
            ->get()->groupBy('unit_code');

        return Inertia::render('platform/master-data/measurement-units/index', [
            'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user()),
            'locales' => DB::table('locales')->where('is_active', true)->orderBy('code')->get(['code', 'native_name']),
            'units' => $units->through(fn (MeasurementUnit $unit): array => [
                'code' => $unit->code, 'name' => $unit->name, 'display_name' => $unit->getAttribute('display_name'),
                'dimension' => $unit->dimension, 'precision' => $unit->precision, 'archived' => $unit->trashed(),
                'translations' => (object) ($translations->get($unit->code)?->mapWithKeys(fn (MeasurementUnitTranslation $row): array => [
                    $row->locale_code => ['display_name' => $row->display_name, 'short_label' => $row->short_label],
                ])->all() ?? []),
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
