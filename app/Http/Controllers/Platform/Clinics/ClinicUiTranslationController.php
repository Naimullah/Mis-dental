<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClinicUiTranslationLifecycleRequest;
use App\Http\Requests\ReviewClinicUiTranslationRequest;
use App\Http\Requests\SaveClinicUiTranslationRequest;
use App\Models\Clinics\Clinic;
use App\Policies\ClinicUiTranslationOverridePolicy;
use App\Services\Clinics\ClinicUiTranslationOverrides;
use App\Services\Clinics\ClinicUiTranslationQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicUiTranslationController extends Controller
{
    public function __construct(private readonly ClinicUiTranslationOverridePolicy $policy) {}

    public function index(Request $request, Clinic $clinic, ClinicUiTranslationQuery $query): Response
    {
        $can = $this->policy->abilities($request->user(), $clinic);
        abort_unless($can['view'], 403);
        $filters = $query->filters($request);

        return Inertia::render('platform/tenants/clinics/ui-translations/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'clinicUiTranslationsUrl' => route('clinic.ui-translations.index', $clinic, false),
            'filters' => $filters,
            'overrides' => $query->paginate($request->user(), $clinic, $filters),
            'catalog' => config('clinic_ui_translations'),
            'eligibleLocales' => $clinic->supportedLocales()->wherePivot('is_enabled', true)
                ->where('locales.is_active', true)->orderBy('locales.code')->pluck('locales.code'),
            'canCreate' => $can['create'],
            'canEdit' => $can['update'],
            'canReview' => $can['review'],
            'canDelete' => $can['delete'],
            'canRestore' => $can['restore'],
        ]);
    }

    public function save(SaveClinicUiTranslationRequest $request, Clinic $clinic, ClinicUiTranslationOverrides $service, ?int $override = null): RedirectResponse
    {
        $service->save($request->user(), $clinic, $request->validated(), $override, $request->routeIs('platform.tenants.clinics.ui-translations.update'));

        return back();
    }

    public function destroy(ClinicUiTranslationLifecycleRequest $request, Clinic $clinic, int $override, ClinicUiTranslationOverrides $service): RedirectResponse
    {
        $service->archive($request->user(), $clinic, $override, $request->validated('version'));

        return back();
    }

    public function restore(ClinicUiTranslationLifecycleRequest $request, Clinic $clinic, int $override, ClinicUiTranslationOverrides $service): RedirectResponse
    {
        $service->restore($request->user(), $clinic, $override, $request->validated('version'));

        return back();
    }

    public function review(ReviewClinicUiTranslationRequest $request, Clinic $clinic, int $override, ClinicUiTranslationOverrides $service): RedirectResponse
    {
        $service->review($request->user(), $clinic, $override, $request->validated('decision'), $request->validated('version'));

        return back();
    }
}
