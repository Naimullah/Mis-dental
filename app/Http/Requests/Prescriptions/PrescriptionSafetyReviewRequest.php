<?php

namespace App\Http\Requests\Prescriptions;

use App\Enums\PrescriptionWarningType;
use App\Models\Branches\ClinicBranch;
use App\Policies\PrescriptionSafetyReviewPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PrescriptionSafetyReviewRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(PrescriptionSafetyReviewPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && ($policy->grants($this->user(), $branch)[$this->action()] ?? false);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $text = ['bail', 'required', 'string', 'max:5000', 'regex:/[\p{L}\p{N}]/u',
            'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'];
        $rules = ['version' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']] + match ($this->action()) {
            'create' => [
                'warning_type' => ['required', Rule::enum(PrescriptionWarningType::class)->except(PrescriptionWarningType::Overall)],
                'patient_allergy_id' => ['required_if:warning_type,allergy', 'prohibited_unless:warning_type,allergy', 'nullable', 'integer', 'min:1'],
                'finding_text' => $text,
            ],
            'complete' => ['finding_text' => $text, 'confirmed' => ['required', 'accepted']],
            'resolve', 'override' => ['decision_reason' => $text],
            default => abort(403),
        };
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['review' => __('Check the safety review fields.')]);
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'patient_allergy_id.*' => __('Select an allergy for this patient.'),
            'finding_text.*' => __('Enter a finding or review summary of up to 5,000 characters.'),
            'decision_reason.*' => __('Enter the reason for this decision, up to 5,000 characters.'),
            'confirmed.*' => __('Confirm that you reviewed all three sections.'),
            'warning_type.*' => __('Select a warning type.'),
            'version.*' => __('This prescription changed. Reopen it and try again.'),
        ];
    }
}
