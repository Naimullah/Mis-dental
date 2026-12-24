<?php

namespace App\Http\Controllers\Clinic\Patients;

use App\Models\Branches\ClinicBranch;
use App\Services\Patients\PatientCommunicationMethodService;
use App\Services\Patients\PatientRegistry;
use App\Support\SafeText;
use Illuminate\Http\Request;

final class PatientRegistryController
{
    public function __construct(private PatientRegistry $registry, private PatientCommunicationMethodService $methods) {}

    public function address(Request $request, string $clinic, ClinicBranch $branch, int $patient)
    {
        $optional = ['nullable', 'string', 'max:160', SafeText::rule()];

        return $this->save($request, $branch, $patient, [
            'address_type' => 'required|in:home,work,other',
            'administrative_area_id' => 'required|integer|min:1',
            'city_or_locality' => ['required', 'string', 'max:160', SafeText::rule()],
            'street_address' => ['required', 'string', 'max:1000', SafeText::rule()],
            'neighborhood' => $optional, 'landmark' => $optional, 'postal_code' => ['nullable', 'string', 'max:40', SafeText::rule()],
        ]);
    }

    public function endAddress(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $record)
    {
        return $this->save($request, $branch, $patient, [], $record);
    }

    public function document(Request $request, string $clinic, ClinicBranch $branch, int $patient)
    {
        return $this->save($request, $branch, $patient, [
            'document_number' => ['required', 'string', 'max:100', SafeText::rule()],
            'document_type_id' => 'required|integer|min:1',
            'issued_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'expires_on' => 'nullable|date_format:Y-m-d|after_or_equal:issued_on',
        ]);
    }

    public function verifyDocument(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $record)
    {
        return $this->save($request, $branch, $patient, ['document_number' => ['required', 'string', 'max:100', SafeText::rule()]], $record);
    }

    public function primary(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $record)
    {
        return $this->save($request, $branch, $patient, [], $record);
    }

    public function open(Request $request, string $clinic, ClinicBranch $branch, int $patient)
    {
        return $this->save($request, $branch, $patient, ['patient_no' => 'required|string|max:40']);
    }

    public function decide(Request $request, string $clinic, ClinicBranch $branch, int $patient, int $record)
    {
        return $this->save($request, $branch, $patient, [
            'result' => 'required|in:duplicate,distinct,inconclusive',
            'notes' => ['nullable', 'string', 'max:1000', SafeText::rule()],
        ], $record);
    }

    private function save(Request $request, ClinicBranch $branch, int $patient, array $rules, ?int $id = null)
    {
        abort_if(array_diff_key($request->except('_method', '_token'), $rules), 422);
        $this->registry->change($request->user(), $branch, $patient, $request->route()->getActionMethod(), $request->validate($rules), $id);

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
