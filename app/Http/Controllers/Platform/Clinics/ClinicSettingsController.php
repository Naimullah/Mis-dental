<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateClinicSettingsRequest;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicSetting;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicSettingsListing;
use App\Services\Clinics\ClinicSettingsService;
use App\Services\Teeth\ToothNumbering;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicSettingsController extends Controller
{
    public function index(Request $request, ClinicSettingsListing $listing, ToothNumbering $numbering): Response
    {
        $filters = $listing->filters($request);

        return Inertia::render('platform/tenants/clinic-settings/index', [
            'clinics' => $listing->paginate($filters),
            'numberingSystems' => $numbering->activeSystems(app()->getLocale()),
            'filters' => $filters,
            'statuses' => array_map(fn (ClinicStatus $status): array => ['value' => $status->value, 'label' => $status->label()], ClinicStatus::cases()),
        ]);
    }

    public function show(Request $request, Clinic $clinic, ToothNumbering $numbering): Response
    {
        return Inertia::render('platform/tenants/clinic-settings/show', [
            'clinic' => $clinic->only(['id', 'code', 'name']),
            'settings' => $clinic->settings()->firstOrNew(),
            'numberingSystems' => $numbering->activeSystems(app()->getLocale()),
            'paperSizes' => ClinicSetting::PAPER_SIZES,
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_CLINIC_SETTINGS),
        ]);
    }

    public function update(UpdateClinicSettingsRequest $request, Clinic $clinic, ClinicSettingsService $settings): RedirectResponse
    {
        $settings->update($request->user(), $clinic, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Clinic settings saved.')]);

        return to_route('platform.tenants.clinic-settings.show', $clinic);
    }
}
