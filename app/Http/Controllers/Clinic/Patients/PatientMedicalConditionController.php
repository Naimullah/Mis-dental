<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Requests\Patients\PatientMedicalConditionRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientMedicalConditionService;
use Illuminate\Http\RedirectResponse;

final class PatientMedicalConditionController
{
    public function __invoke(PatientMedicalConditionRequest $request, PatientMedicalConditionService $service, string $clinic, ClinicBranch $branch, int $patient, ?int $entry = null): RedirectResponse
    {
        $service->save($request->user(), $branch, $patient, $entry, $request->validated());

        return back(303);
    }
}
