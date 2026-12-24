<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\ClinicLegalEntityStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\CloseLegalEntityTaxRegistrationRequest;
use App\Http\Requests\CreateLegalEntityTaxRegistrationRequest;
use App\Models\Clinics\Clinic;
use App\Policies\LegalEntityTaxRegistrationPolicy;
use App\Services\Clinics\LegalEntityTaxRegistrationQuery;
use App\Services\Clinics\LegalEntityTaxRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LegalEntityTaxRegistrationController extends Controller
{
    public function __construct(private readonly LegalEntityTaxRegistrationService $service) {}

    public function index(Request $request, Clinic $clinic, LegalEntityTaxRegistrationQuery $query, LegalEntityTaxRegistrationPolicy $policy): Response
    {
        $abilities = $policy->abilities($request->user(), $clinic);
        abort_unless($abilities['view'], 403);
        $filters = $query->filters($request);

        return Inertia::render('clinic/legal-entity-tax-registrations/index', [
            'clinic' => $clinic->only('id', 'name'),
            'registrations' => $query->paginate($request->user(), $clinic, $filters),
            'filters' => $filters,
            'eligibleEntities' => $abilities['create']
                ? $clinic->legalEntities()->where('registration_status', ClinicLegalEntityStatus::Registered->value)
                    ->orderBy('legal_name')->orderBy('id')->get(['id', 'legal_name'])
                : [],
            'abilities' => $abilities,
        ]);
    }

    public function store(CreateLegalEntityTaxRegistrationRequest $request, Clinic $clinic, int $legalEntity): RedirectResponse
    {
        $this->service->create($request->user(), $clinic, $legalEntity, $request->validated());

        return back();
    }

    public function close(CloseLegalEntityTaxRegistrationRequest $request, Clinic $clinic, int $legalEntity, int $taxRegistration): RedirectResponse
    {
        $this->service->close($request->user(), $clinic, $legalEntity, $taxRegistration, $request->validated('valid_until'));

        return back();
    }
}
