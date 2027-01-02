<?php

namespace App\Http\Requests\Patients;

use App\Models\Branches\ClinicBranch;
use App\Policies\PatientToothEventPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class PatientToothEventRequest extends FormRequest
{
    public function authorize(PatientToothEventPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && $policy->create($this->user(), $branch);
    }

    protected function prepareForValidation(): void
    {
        abort_if(array_diff_key($this->except('_token'), $this->rules()) !== [], 422);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'examination_id' => 'nullable|required_without:procedure_id|prohibits:procedure_id|integer|min:1',
            'procedure_id' => 'nullable|required_without:examination_id|prohibits:examination_id|integer|min:1',
            'tooth_id' => 'nullable|integer|min:1',
            'tooth_status_code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9_]+$/D'],
        ];
    }
}
