<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicLicenseStatus as Status;
use App\Enums\LicenseAppliesTo;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveClinicLicenseRequest;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicLicense;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LicenseTypes\LicenseType;
use App\Models\Permissions\Permission;
use App\Services\CatalogTranslations\TypeTranslations;
use App\Services\Clinics\ClinicLicenseQuery;
use App\Services\Clinics\ClinicLicenseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** T01.06 clinic licenses. There is no delete route. */
class ClinicLicenseController extends Controller
{
    public function __construct(private readonly ClinicLicenseService $service) {}

    public function index(Request $request, ClinicLicenseQuery $query): Response
    {
        $filters = $query->filters($request);
        $locale = app()->getLocale();

        return Inertia::render('platform/tenants/clinic-licenses/index', [
            'licenses' => $query->paginate($filters, $locale),
            'filters' => $filters,
            'clinics' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']),
            'legalEntities' => ClinicLegalEntity::query()
                ->where('registration_status', '!=', ClinicLegalEntityStatus::Retired->value)
                ->orderBy('legal_name')->orderBy('id')->get(['id', 'clinic_id', 'legal_name', 'country_code']),
            'licenseTypes' => LicenseType::query()->where('applies_to', LicenseAppliesTo::LegalEntity->value)
                ->where('is_active', true)
                ->select(['id', 'country_code'])
                ->selectSub(app(TypeTranslations::class)->licenseTypeName('license_types.id', $locale), 'name')
                ->orderBy('name')->orderBy('id')->toBase()->get(),
            'statuses' => array_map(fn (Status $status): array => ['value' => $status->value, 'label' => $status->label()], Status::cases()),
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_LICENSES),
            'canVerify' => $request->user()->can(Permission::VERIFY_CLINIC_LICENSES),
        ]);
    }

    public function store(SaveClinicLicenseRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(SaveClinicLicenseRequest $request, Clinic $clinic, ClinicLicense $license): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, $license->id, $request->validated());

        return back();
    }

    public function verify(Request $request, Clinic $clinic, ClinicLicense $license): RedirectResponse
    {
        $this->service->decide($request->user(), $clinic, $license->id, Status::Verified);

        return back();
    }

    public function reject(Request $request, Clinic $clinic, ClinicLicense $license): RedirectResponse
    {
        $this->service->decide($request->user(), $clinic, $license->id, Status::Rejected);

        return back();
    }
}
