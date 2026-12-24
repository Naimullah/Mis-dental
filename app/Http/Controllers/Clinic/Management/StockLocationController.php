<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\StockLocationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StockLocationRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\StockLocation;
use App\Policies\StockLocationPolicy;
use App\Services\Inventory\StockLocations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class StockLocationController extends Controller
{
    public function __construct(private readonly StockLocations $locations, private readonly StockLocationPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'view');
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = ['q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['active', 'inactive', 'archived'], true) ? $status : 'all',
            'sort' => in_array($sort, ['code', 'name', 'location_type', 'status'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc'];
        $query = StockLocation::query()->where('clinic_id', $clinic->id)->where('branch_id', $branch->id);
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])->orWhereRaw("LOWER(location_type) LIKE ? ESCAPE '!'", [$term]));
        }

        return Inertia::render('clinic/stock-locations/index', [
            'clinic' => $clinic->only(['id', 'name']), 'branch' => $branch->only(['id', 'name']), 'filters' => $filters,
            'abilities' => ['create' => $this->allowed($request, $clinic, $branch, 'create'), 'update' => $this->allowed($request, $clinic, $branch, 'update')],
            'locations' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')->paginate(25)->withQueryString()
                ->through(fn (StockLocation $location): array => [...$location->only(['id', 'code', 'name', 'location_type']), 'status' => $location->status->value, 'archived' => $location->trashed()]),
        ]);
    }

    public function store(StockLocationRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'create');
        $this->locations->create($request->user(), $clinic, $branch, $request->validated());

        return back();
    }

    public function update(StockLocationRequest $request, Clinic $clinic, ClinicBranch $branch, int $location): RedirectResponse
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'update');
        $this->locations->update($request->user(), $clinic, $branch, $location, $request->validated());

        return back();
    }

    public function activate(Request $request, Clinic $clinic, ClinicBranch $branch, int $location): RedirectResponse
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'update');
        $this->locations->setStatus($request->user(), $clinic, $branch, $location, StockLocationStatus::Active);

        return back();
    }

    public function deactivate(Request $request, Clinic $clinic, ClinicBranch $branch, int $location): RedirectResponse
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'update');
        $this->locations->setStatus($request->user(), $clinic, $branch, $location, StockLocationStatus::Inactive);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicBranch $branch, int $location): RedirectResponse
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'update');
        $this->locations->archive($request->user(), $clinic, $branch, $location);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, ClinicBranch $branch, int $location): RedirectResponse
    {
        $this->policy->authorize($request->user(), $clinic, $branch, 'update');
        $this->locations->restore($request->user(), $clinic, $branch, $location);

        return back();
    }

    private function allowed(Request $request, Clinic $clinic, ClinicBranch $branch, string $action): bool
    {
        try {
            $this->policy->authorize($request->user(), $clinic, $branch, $action);

            return true;
        } catch (HttpException) {
            return false;
        }
    }
}
