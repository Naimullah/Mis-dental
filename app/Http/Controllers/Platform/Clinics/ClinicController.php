<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicAction;
use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreClinicRequest;
use App\Http\Requests\UpdateClinicRequest;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicExporter;
use App\Services\Clinics\ClinicQuery;
use App\Services\Clinics\ClinicService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** P05.01 clinics (platform administration). */
class ClinicController extends Controller
{
    public function __construct(
        private readonly ClinicService $clinics,
        private readonly ClinicQuery $query,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $this->query->filters($request);
        $canTranslate = $request->user()->can(Permission::MANAGE_CLINIC_TRANSLATIONS);
        $query = $this->query->build($filters, app()->getLocale());
        if ($canTranslate) {
            $query->with('translations:clinic_id,locale_code,display_name,public_description');
        }
        $options = fn (array $cases): array => array_map(
            fn (ClinicStatus|ClinicFacilityType|ClinicOwnershipType $case): array => ['value' => $case->value, 'label' => $case->label()],
            $cases,
        );

        return Inertia::render('platform/tenants/clinics/index', [
            'clinics' => $query->paginate($filters['per_page'])->withQueryString()
                ->through(fn (Clinic $clinic): array => [
                    'id' => $clinic->id,
                    'code' => $clinic->code,
                    'name' => $clinic->name,
                    'localized_name' => $clinic->localized_name,
                    'public_description' => $clinic->public_description,
                    ...($canTranslate ? ['translations' => $clinic->translations] : []),
                    'short_name' => $clinic->short_name,
                    'facility_type' => $clinic->facility_type,
                    'ownership_type' => $clinic->ownership_type,
                    'status' => $clinic->status->value,
                    'allowed_actions' => array_column(ClinicAction::availableFor($clinic->status), 'value'),
                    'default_locale_code' => $clinic->default_locale_code,
                    'created_at' => $clinic->created_at?->toIso8601String(),
                    'updated_at' => $clinic->updated_at?->toIso8601String(),
                ]),
            'filters' => $filters,
            'statusOptions' => $options(ClinicStatus::cases()),
            'facilityTypeOptions' => $options(ClinicFacilityType::cases()),
            'ownershipTypeOptions' => $options(ClinicOwnershipType::cases()),
            // Not named "locales": that shared prop feeds the interface language switcher.
            'languageOptions' => Locale::query()->where('is_active', true)->orderBy('code')
                ->get(['code', 'english_name', 'native_name'])
                ->map(fn (Locale $locale): array => [
                    'code' => $locale->code,
                    'name' => $locale->native_name ?: $locale->english_name,
                ]),
            'canCreate' => $request->user()->can('create', Clinic::class),
            'canUpdate' => $request->user()->can(Permission::UPDATE_CLINICS),
            'canManageSupportedLocales' => $request->user()->can(Permission::MANAGE_CLINIC_SUPPORTED_LOCALES),
            'canViewDentists' => $request->user()->can(Permission::VIEW_DENTISTS),
            'canViewEmployees' => $request->user()->can(Permission::VIEW_EMPLOYEES),
            'canViewDepartments' => $request->user()->can(Permission::VIEW_DEPARTMENTS),
            'canViewAnnouncements' => $request->user()->can(Permission::VIEW_ANNOUNCEMENTS),
            'canViewCrossBorderApprovals' => $request->user()->can(Permission::VIEW_CROSS_BORDER_APPROVALS),
            'canViewSubscriptions' => $request->user()->can(Permission::VIEW_CLINIC_SUBSCRIPTIONS),
            'canViewUiTranslations' => $request->user()->can(Permission::VIEW_CLINIC_UI_TRANSLATIONS),
            'canViewSupportedLocales' => $request->user()->can(Permission::VIEW_CLINIC_SUPPORTED_LOCALES),
            'canTranslate' => $canTranslate,
            'translationLocales' => $canTranslate
                ? Locale::query()->orderBy('english_name')->get(['code', 'english_name', 'native_name', 'is_active'])
                : [],
            'exportsAvailable' => ClinicExporter::available(),
        ]);
    }

    public function store(StoreClinicRequest $request): RedirectResponse
    {
        $clinic = $this->clinics->create($this->actor($request), $request->only([
            'code', 'name', 'short_name', 'facility_type', 'ownership_type', 'default_locale_code',
        ]));

        return $this->done(__('Clinic :code created as a draft.', ['code' => $clinic->code]));
    }

    public function update(UpdateClinicRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->clinics->update($this->actor($request), $clinic->id, $request->only([
            'name', 'short_name', 'facility_type', 'ownership_type', 'default_locale_code',
        ]));

        return $this->done(__('Clinic :code updated.', ['code' => $clinic->code]));
    }

    public function activate(Request $request, Clinic $clinic): RedirectResponse
    {
        return $this->statusDone($this->clinics->activate($this->actor($request), $clinic->id));
    }

    public function suspend(Request $request, Clinic $clinic): RedirectResponse
    {
        return $this->statusDone($this->clinics->suspend($this->actor($request), $clinic->id));
    }

    public function reactivate(Request $request, Clinic $clinic): RedirectResponse
    {
        return $this->statusDone($this->clinics->reactivate($this->actor($request), $clinic->id));
    }

    public function close(Request $request, Clinic $clinic): RedirectResponse
    {
        return $this->statusDone($this->clinics->close($this->actor($request), $clinic->id));
    }

    private function statusDone(Clinic $clinic): RedirectResponse
    {
        return $this->done(__('Clinic :code is now :status.', [
            'code' => $clinic->code,
            'status' => $clinic->status->label(),
        ]));
    }

    public function exportXlsx(Request $request, ClinicExporter $exporter): HttpResponse
    {
        return $exporter->xlsx($this->query->build($this->query->filters($request), app()->getLocale()));
    }

    public function exportPdf(Request $request, ClinicExporter $exporter): HttpResponse
    {
        return $exporter->pdf($this->query->build($this->query->filters($request), app()->getLocale()));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
