<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicLicenseStatus as Status;
use App\Enums\ClinicStatus;
use App\Enums\LicenseAppliesTo;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchLicenseRequest;
use App\Models\Branches\BranchLicense;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\LicenseTypes\LicenseType;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\CatalogTranslations\TypeTranslations;
use App\Services\Clinics\BranchLicenseQuery;
use App\Services\Clinics\BranchLicenseService;
use App\Services\Clinics\ClinicLicenseQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BranchLicenseController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, ClinicLicenseQuery $lists, BranchLicenseQuery $query, BranchMembershipAccess $access): Response
    {
        $filters = $lists->filters($request);
        unset($filters['clinic']);
        $filters['lifecycle'] = $request->query('lifecycle') === 'removed' ? 'removed' : 'active';
        $open = $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed;
        $clinicUser = $request->user()->scope === 'clinic';
        $permissions = $clinicUser ? $access->permissions($request->user(), $branch) : [];
        $locale = app()->getLocale();
        $types = LicenseType::query()->where('country_code', $branch->country_iso2)
            ->where('applies_to', LicenseAppliesTo::Facility->value)
            ->select(['id', 'is_active'])
            ->selectSub(app(TypeTranslations::class)->licenseTypeName('license_types.id', $locale), 'display_name')
            ->orderBy('display_name')->orderBy('id')->toBase()->get()
            ->map(fn ($type): array => ['id' => $type->id, 'name' => $type->display_name, 'is_active' => (bool) $type->is_active]);

        return Inertia::render('platform/tenants/clinics/branches/licenses/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name']),
            'branchLicensesUrl' => route($clinicUser ? 'clinic.branches.licenses.index' : 'platform.tenants.clinics.branches.licenses.index', [$clinic, $branch], false),
            'licenses' => $query->paginate($branch, $filters, $locale),
            'filters' => $filters,
            'types' => $types,
            'statuses' => array_map(fn (Status $status): array => ['value' => $status->value, 'label' => $status->label()], Status::cases()),
            'canManage' => $open && ($clinicUser
                ? in_array(Permission::MANAGE_BRANCH_LICENSES_SCOPED, $permissions, true)
                : $request->user()->can(Permission::MANAGE_BRANCH_LICENSES)),
            'canVerify' => $open && ($clinicUser
                ? in_array(Permission::VERIFY_BRANCH_LICENSES_SCOPED, $permissions, true)
                : $request->user()->can(Permission::VERIFY_BRANCH_LICENSES)),
        ]);
    }

    public function store(SaveBranchLicenseRequest $request, Clinic $clinic, ClinicBranch $branch, BranchLicenseService $service): RedirectResponse
    {
        $service->save($request->user(), $clinic, $branch, null, $request->validated());

        return back();
    }

    public function update(SaveBranchLicenseRequest $request, Clinic $clinic, ClinicBranch $branch, BranchLicense $license, BranchLicenseService $service): RedirectResponse
    {
        $service->save($request->user(), $clinic, $branch, $license->id, $request->validated());

        return back();
    }

    public function decide(Request $request, Clinic $clinic, ClinicBranch $branch, BranchLicense $license, BranchLicenseService $service): RedirectResponse
    {
        $data = $request->validate(['verification_status' => ['required', 'string', Rule::in(['verified', 'rejected'])]]);
        $service->decide($request->user(), $clinic, $branch, $license->id, Status::from($data['verification_status']));

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicBranch $branch, BranchLicense $license, BranchLicenseService $service): RedirectResponse
    {
        $service->delete($request->user(), $clinic, $branch, $license->id);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, ClinicBranch $branch, int $license, BranchLicenseService $service): RedirectResponse
    {
        $service->restore($request->user(), $clinic, $branch, $license);

        return back();
    }
}
