<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Requests\Patients\PatientAddressRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientAddress;
use App\Services\Patients\PatientAddressService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientAddressController
{
    public function __construct(private readonly PatientAddressService $addresses) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): Response
    {
        Inertia::encryptHistory();
        $filters = array_filter($request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', Rule::in(PatientAddress::TYPES)],
            'state' => ['nullable', Rule::in(['in_use', 'ended'])],
            'area' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', Rule::in(['valid_from', 'city_or_locality', 'patient_no'])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]), fn ($value) => $value !== null);

        return Inertia::render('clinic/patient-addresses/index', [
            'branchName' => $branch->name,
            'url' => route('clinic.patients.addresses.index', [$clinic, $branch], false),
            'patientsUrl' => route('clinic.patients.index', [$clinic, $branch], false),
            'filters' => (object) $filters,
            'addresses' => $this->addresses->listing($request->user(), $branch, $filters),
            'areas' => $this->addresses->usedAreas($branch),
        ]);
    }

    public function store(PatientAddressRequest $request, string $clinic, ClinicBranch $branch, int $patient): RedirectResponse
    {
        $this->addresses->save($request->user(), $branch, $patient, $request->validated());

        return back(303);
    }

    public function end(PatientAddressRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $record): RedirectResponse
    {
        $this->addresses->end($request->user(), $branch, $patient, $record);

        return back(303);
    }
}
