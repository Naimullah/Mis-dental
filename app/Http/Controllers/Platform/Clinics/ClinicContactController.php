<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicContactType;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveClinicContactRequest;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicContact;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicContactQuery;
use App\Services\Clinics\ClinicContactService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicContactController extends Controller
{
    public function __construct(private readonly ClinicContactService $service) {}

    public function index(Request $request, ClinicContactQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/tenants/clinic-contacts/index', [
            'contacts' => $query->paginate($filters),
            'filters' => $filters,
            'clinics' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']),
            'types' => array_map(fn (ClinicContactType $type): array => ['value' => $type->value, 'label' => $type->label()], ClinicContactType::cases()),
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_CONTACTS),
        ]);
    }

    public function store(SaveClinicContactRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(SaveClinicContactRequest $request, Clinic $clinic, ClinicContact $contact): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, $contact->id, $request->validated());

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicContact $contact): RedirectResponse
    {
        $this->service->remove($request->user(), $clinic, $contact->id);

        return back();
    }
}
