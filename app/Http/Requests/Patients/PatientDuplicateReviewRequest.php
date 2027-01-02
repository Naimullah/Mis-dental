<?php

namespace App\Http\Requests\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientDuplicateReview;
use App\Policies\PatientDuplicateReviewPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PatientDuplicateReviewRequest extends FormRequest
{
    public function authorize(PatientDuplicateReviewPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && match ($this->method()) {
            'POST' => $policy->create($this->user(), $branch),
            'PATCH' => $policy->update($this->user(), $branch),
            default => false,
        };
    }

    protected function prepareForValidation(): void
    {
        abort_if(array_diff_key($this->except('_method', '_token'), $this->rules()) !== [], 422);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return ['patient_no' => ['required', 'string', 'max:40', SafeText::rule()]];
        }

        return [
            'result' => ['required', 'string', Rule::in(PatientDuplicateReview::RESULTS)],
            'notes' => ['nullable', 'string', 'max:1000', SafeText::rule()],
        ];
    }
}
