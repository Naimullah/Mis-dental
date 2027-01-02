<?php

namespace App\Http\Requests\Patients;

use App\Models\Branches\ClinicBranch;
use App\Policies\PatientIdentityDocumentPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class PatientIdentityDocumentRequest extends FormRequest
{
    public function authorize(PatientIdentityDocumentPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && match ($this->route()->getActionMethod()) {
            'document' => $policy->create($this->user(), $branch),
            'verifyDocument', 'primary' => $policy->update($this->user(), $branch),
            default => false,
        };
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $number = ['document_number' => ['required', 'string', 'max:100', SafeText::rule()]];

        return match ($this->route()->getActionMethod()) {
            'document' => $number + [
                'document_type_id' => 'required|integer|min:1',
                'issued_on' => 'required|date_format:Y-m-d|before_or_equal:today',
                'expires_on' => 'nullable|date_format:Y-m-d|after_or_equal:issued_on',
            ],
            'verifyDocument' => $number,
            default => [],
        };
    }

    protected function prepareForValidation(): void
    {
        abort_if(array_diff_key($this->except('_method', '_token'), $this->rules()) !== [], 422);
    }
}
