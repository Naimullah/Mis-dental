<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchAddressRequest;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Branches\BranchAddress;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\BranchAddressQuery;
use App\Services\Clinics\BranchAddressService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BranchAddressController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, BranchAddressQuery $query, BranchMembershipAccess $access): Response
    {
        $clinicUser = $request->user()->scope === 'clinic';
        $managePermission = $clinicUser
            ? Permission::MANAGE_BRANCH_ADDRESSES_SCOPED
            : Permission::MANAGE_BRANCH_ADDRESSES;
        $canManage = $clinicUser
            ? in_array($managePermission, $access->permissions($request->user(), $branch), true)
            : $request->user()->can($managePermission);

        return Inertia::render('platform/tenants/clinics/branches/addresses/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'country_iso2']),
            'addresses' => $query->paginate($branch, $request),
            'filters' => $query->filters($request),
            'areas' => AdministrativeArea::query()->where('country_code', $branch->country_iso2)
                ->where(fn ($areas) => $areas->where('is_active', true)
                    ->orWhereIn('id', $branch->addresses()->select('administrative_area_id')))
                ->orderBy('canonical_name')->orderBy('id')->get(['id', 'canonical_name', 'is_active']),
            'branchAddressesUrl' => route($request->routeIs('clinic.*')
                ? 'clinic.branches.addresses.index'
                : 'platform.tenants.clinics.branches.addresses.index', [$clinic, $branch], false),
            'canManage' => $canManage &&
                $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed && $branch->country_iso2 !== null,
        ]);
    }

    public function store(SaveBranchAddressRequest $request, Clinic $clinic, ClinicBranch $branch, BranchAddressService $service): RedirectResponse
    {
        $service->create($request->user(), $clinic->id, $branch->id, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch address added.')]);

        return back();
    }

    public function update(SaveBranchAddressRequest $request, Clinic $clinic, ClinicBranch $branch, BranchAddress $address, BranchAddressService $service): RedirectResponse
    {
        $service->update($request->user(), $clinic->id, $branch->id, $address->id, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch address updated.')]);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicBranch $branch, int $address, BranchAddressService $service): RedirectResponse
    {
        $service->delete($request->user(), $clinic->id, $branch->id, $address);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch address removed.')]);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, ClinicBranch $branch, int $address, BranchAddressService $service): RedirectResponse
    {
        $service->restore($request->user(), $clinic->id, $branch->id, $address);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Branch address restored.')]);

        return back();
    }
}
