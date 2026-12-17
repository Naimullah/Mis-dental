<?php

namespace App\Http\Controllers\Platform\LegalEntities;

use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\CloseLegalEntityTaxRegistrationRequest;
use App\Http\Requests\CreateLegalEntityTaxRegistrationRequest;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LegalEntities\LegalEntityTaxRegistration;
use App\Models\Permissions\Permission;
use App\Services\Clinics\LegalEntityTaxRegistrationQuery;
use App\Services\Clinics\LegalEntityTaxRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LegalEntityTaxRegistrationController extends Controller
{
    public function __construct(private readonly LegalEntityTaxRegistrationService $service) {}

    public function index(Request $request, LegalEntityTaxRegistrationQuery $query): Response
    {
        $filters = $query->filters($request);
        $canManage = $request->user()->can(Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS);

        return Inertia::render('platform/tenants/legal-entity-tax-registrations/index', [
            'registrations' => $query->paginate($filters),
            'filters' => $filters,
            'clinics' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'eligibleEntities' => $canManage
                ? ClinicLegalEntity::query()->with('clinic:id,name')
                    ->where('registration_status', ClinicLegalEntityStatus::Registered->value)
                    ->whereHas('clinic', fn ($clinic) => $clinic->where('status', '<>', ClinicStatus::Closed->value))
                    ->orderBy('legal_name')->orderBy('id')->get(['id', 'clinic_id', 'legal_name'])
                : [],
            'canManage' => $canManage,
        ]);
    }

    public function store(CreateLegalEntityTaxRegistrationRequest $request, Clinic $clinic, ClinicLegalEntity $legalEntity): RedirectResponse
    {
        $this->service->create($request->user(), $clinic, $legalEntity, $request->validated());

        return back();
    }

    public function close(CloseLegalEntityTaxRegistrationRequest $request, Clinic $clinic, ClinicLegalEntity $legalEntity, LegalEntityTaxRegistration $taxRegistration): RedirectResponse
    {
        $this->service->close($request->user(), $clinic, $legalEntity, $taxRegistration->id, $request->validated('valid_until'));

        return back();
    }
}
