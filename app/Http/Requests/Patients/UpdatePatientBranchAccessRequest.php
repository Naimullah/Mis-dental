<?php

namespace App\Http\Requests\Patients;

use Illuminate\Validation\Validator;

final class UpdatePatientBranchAccessRequest extends PatientBranchAccessRequest
{
    public function rules(): array
    {
        return [];
    }

    protected function validateOperation(Validator $validator): void
    {
        $validator->errors()->add('request', __('Patient branch grants cannot be edited.'));
    }
}
