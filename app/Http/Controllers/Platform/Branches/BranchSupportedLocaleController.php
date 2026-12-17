<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchLocaleAction;
use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateBranchSupportedLocaleRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\BranchSupportedLocales;
use App\Services\Clinics\ClinicSupportedLocaleQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BranchSupportedLocaleController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, ClinicSupportedLocaleQuery $query): Response
    {
        $filters = $query->filters($request);
        $url = route('platform.tenants.clinics.branches.supported-locales.index', [$clinic, $branch], false);

        return Inertia::render('platform/tenants/clinics/supported-locales/index', [
            'clinic' => $clinic->only(['id', 'name', 'default_locale_code']),
            'branch' => $branch->only(['id', 'name', 'default_locale_code']),
            'branchSupportedLocalesUrl' => $url,
            'canInheritDefault' => $branch->status !== BranchStatus::Active,
            'filters' => $filters,
            'clinicLocales' => $query->paginate($clinic, $filters, $branch),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed
                && $request->user()->can(Permission::MANAGE_BRANCH_SUPPORTED_LOCALES),
        ]);
    }

    public function update(UpdateBranchSupportedLocaleRequest $request, Clinic $clinic, ClinicBranch $branch, string $locale, BranchSupportedLocales $service): RedirectResponse
    {
        $service->update($request->user(), $clinic, $branch, $locale, BranchLocaleAction::from($request->validated('action')));

        return back();
    }
}
