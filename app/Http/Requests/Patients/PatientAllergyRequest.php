<?php

namespace App\Http\Requests\Patients;

use App\Enums\PatientAllergySeverity;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) needs substance, reaction and severity; update (PUT) may send any subset.
 * Status and review date are never accepted here: they change only through named actions.
 */
final class PatientAllergyRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            'substance_name' => [...$required, 'string', 'max:180', SafeText::rule()],
            'reaction' => [...$required, 'string', 'max:160', SafeText::rule()],
            'severity' => [...$required, Rule::enum(PatientAllergySeverity::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'substance_name.required' => __('Enter the substance.'),
            'reaction.required' => __('Enter the reaction, or Unknown.'),
            'severity.required' => __('Choose a severity.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected allergy fields were submitted.'));
                }
            },
        ];
    }
}
