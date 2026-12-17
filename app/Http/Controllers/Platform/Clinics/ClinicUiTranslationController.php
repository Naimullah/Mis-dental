<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewClinicUiTranslationRequest;
use App\Http\Requests\SaveClinicUiTranslationRequest;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicUiTranslationOverrides;
use App\Services\Clinics\ClinicUiTranslationQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicUiTranslationController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicUiTranslationQuery $query): Response
    {
        $filters = $query->filters($request);
        $open = $clinic->status !== ClinicStatus::Closed;

        return Inertia::render('platform/tenants/clinics/ui-translations/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'clinicUiTranslationsUrl' => route('platform.tenants.clinics.ui-translations.index', $clinic, false),
            'filters' => $filters,
            'overrides' => $query->paginate($clinic, $filters),
            'catalog' => config('clinic_ui_translations'),
            'eligibleLocales' => $clinic->supportedLocales()->wherePivot('is_enabled', true)
                ->where('locales.is_active', true)->orderBy('locales.code')->pluck('locales.code'),
            'canEdit' => $open && $request->user()->can(Permission::EDIT_CLINIC_UI_TRANSLATIONS),
            'canReview' => $open && $request->user()->can(Permission::REVIEW_CLINIC_UI_TRANSLATIONS),
        ]);
    }

    public function update(SaveClinicUiTranslationRequest $request, Clinic $clinic, ClinicUiTranslationOverrides $service): RedirectResponse
    {
        $service->save($request->user(), $clinic, $request->validated());

        return back();
    }

    public function review(ReviewClinicUiTranslationRequest $request, Clinic $clinic, int $override, ClinicUiTranslationOverrides $service): RedirectResponse
    {
        $service->review($request->user(), $clinic, $override, $request->validated('decision'), $request->validated('version'));

        return back();
    }
}
