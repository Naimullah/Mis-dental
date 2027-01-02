<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Http\Requests\Patients\PatientDuplicateReviewRequest;
use App\Http\Requests\Patients\PatientIdentityDocumentRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientCommunicationMethodService;
use App\Services\Patients\PatientDuplicateReviewService;
use App\Services\Patients\PatientIdentityDocumentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PatientRegistryController
{
    public function __construct(
        private PatientDuplicateReviewService $reviews,
        private PatientCommunicationMethodService $methods,
        private PatientIdentityDocumentService $documents,
    ) {}

    public function document(PatientIdentityDocumentRequest $request, string $clinic, ClinicBranch $branch, int $patient)
    {
        $this->documents->change($request->user(), $branch, $patient, __FUNCTION__, $request->validated());

        return back(303);
    }

    public function verifyDocument(PatientIdentityDocumentRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $record)
    {
        $this->documents->change($request->user(), $branch, $patient, __FUNCTION__, $request->validated(), $record);

        return back(303);
    }

    public function primary(PatientIdentityDocumentRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $record)
    {
        $this->documents->change($request->user(), $branch, $patient, __FUNCTION__, $request->validated(), $record);

        return back(303);
    }

    public function open(PatientDuplicateReviewRequest $request, string $clinic, ClinicBranch $branch, int $patient): RedirectResponse
    {
        $this->reviews->open($request->user(), $branch, $patient, $request->validated('patient_no'));

        return back(303);
    }

    public function decide(PatientDuplicateReviewRequest $request, string $clinic, ClinicBranch $branch, int $patient, int $record): RedirectResponse
    {
        $this->reviews->decide($request->user(), $branch, $patient, $record, $request->validated('result'), $request->validated('notes'));

        return back(303);
    }

    public function send(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $method)
    {
        $this->methods->sendCode($request->user(), $branch, $patient, $method);

        return back(303);
    }

    public function confirm(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $method)
    {
        $input = $request->validate(['verification_code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
        $this->methods->confirmCode($request->user(),$branch,$patient,$method,$input['verification_code']);

        return back(303);
    }
}
