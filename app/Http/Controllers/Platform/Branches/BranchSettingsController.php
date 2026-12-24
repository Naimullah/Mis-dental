<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateBranchSettingsRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\BranchSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BranchSettingsController extends Controller
{
    public function show(Request $request, Clinic $clinic, ClinicBranch $branch, BranchSettingsService $service): Response
    {
        $inherited = $service->inherited($branch);
        $overrides = $branch->settings?->only(array_keys($inherited)) ?? array_fill_keys(array_keys($inherited), null);

        return Inertia::render('platform/tenants/clinics/branches/settings/show', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name']),
            'branchSettingsUrl' => route('platform.tenants.clinics.branches.settings.show', [$clinic, $branch], false),
            'overrides' => $overrides,
            'inherited' => $inherited,
            'calendars' => config('locale_options.calendars'),
            // The current selection stays listed even when it can no longer be chosen.
            'templates' => $service->selectableTemplates($branch)
                ->orWhere(fn ($query) => $query->where('clinic_id', $clinic->id)->where('id', $overrides['print_template_id']))
                ->orderBy('name')->orderBy('id')->get(['id', 'code', 'name', 'is_active']),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed
                && $request->user()->can(Permission::MANAGE_BRANCH_SETTINGS),
        ]);
    }

    public function storeTemplate(Request $request, Clinic $clinic, ClinicBranch $branch, BranchSettingsService $service): RedirectResponse
    {
        $data = $request->validateWithBag('template', [
            'name' => ['required', 'string', 'max:180'],
            'code' => ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',
                Rule::unique('document_templates')->where('clinic_id', $clinic->id)],
        ]);

        $service->createTemplate($request->user(), $clinic, $branch, $data);

        return back();
    }

    public function update(UpdateBranchSettingsRequest $request, Clinic $clinic, ClinicBranch $branch, BranchSettingsService $service): RedirectResponse
    {
        $service->update($request->user(), $clinic, $branch, $request->validated());

        return back();
    }
}
