<?php

namespace App\Http\Controllers\Platform\LegalEntities;

use App\Enums\ClinicLegalEntityStatus as Status;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveClinicLegalEntityRequest;
use App\Models\Clinics\Clinic;
use App\Models\Countries\Country;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicLegalEntityQuery;
use App\Services\Clinics\ClinicLegalEntityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicLegalEntityController extends Controller
{
    public function __construct(private readonly ClinicLegalEntityService $service) {}

    public function index(Request $request, ClinicLegalEntityQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/tenants/clinic-legal-entities/index', [
            'entities' => $query->paginate($filters),
            'filters' => $filters,
            'clinics' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']),
            'countries' => Country::query()->orderBy('english_name')->orderBy('iso2')->get(['iso2', 'english_name']),
            'statuses' => array_map(fn (Status $status): array => ['value' => $status->value, 'label' => $status->label()], Status::cases()),
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_LEGAL_ENTITIES),
        ]);
    }

    public function store(SaveClinicLegalEntityRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(SaveClinicLegalEntityRequest $request, Clinic $clinic, ClinicLegalEntity $legalEntity): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, $legalEntity->id, $request->validated());

        return back();
    }

    public function register(Request $request, Clinic $clinic, ClinicLegalEntity $legalEntity): RedirectResponse
    {
        $this->service->transition($request->user(), $clinic, $legalEntity->id, Status::Registered);

        return back();
    }

    public function retire(Request $request, Clinic $clinic, ClinicLegalEntity $legalEntity): RedirectResponse
    {
        $this->service->transition($request->user(), $clinic, $legalEntity->id, Status::Retired);

        return back();
    }
}
