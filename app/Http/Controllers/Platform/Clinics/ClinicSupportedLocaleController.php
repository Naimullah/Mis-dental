<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicLocaleAction;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateClinicSupportedLocaleRequest;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicSupportedLocaleQuery;
use App\Services\Clinics\ClinicSupportedLocales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicSupportedLocaleController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicSupportedLocaleQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/tenants/clinics/supported-locales/index', [
            'clinic' => $clinic->only(['id', 'name', 'default_locale_code']),
            'clinicSupportedLocalesUrl' => route('platform.tenants.clinics.supported-locales.index', $clinic, false),
            'filters' => $filters,
            'clinicLocales' => $query->paginate($clinic, $filters),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_CLINIC_SUPPORTED_LOCALES),
        ]);
    }

    public function update(UpdateClinicSupportedLocaleRequest $request, Clinic $clinic, string $locale, ClinicSupportedLocales $service): RedirectResponse
    {
        $service->update($request->user(), $clinic, $locale, ClinicLocaleAction::from($request->validated('action')));

        return back();
    }
}
