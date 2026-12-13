<?php

namespace App\Http\Requests\Patients;

use App\Enums\PatientCommunicationType;
use App\Services\Patients\PatientCommunicationValue;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) needs the type and value; update may send any subset.
 * Validates shape only; the route must supply trusted clinic, branch and patient identity.
 */
final class PatientCommunicationMethodRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            'method_type' => [...$required, Rule::enum(PatientCommunicationType::class)],
            'value' => [...$required, 'string', 'max:180', SafeText::rule()],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected patient fields were submitted.'));
                }

                // A value can only be judged together with its type; the service re-checks a partial update.
                $type = is_string($input['method_type'] ?? null) ? PatientCommunicationType::tryFrom($input['method_type']) : null;
                $value = $input['value'] ?? null;
                if ($type !== null && is_string($value) && ! $validator->errors()->has('value')
                    && PatientCommunicationValue::normalize($type, $value) === null) {
                    $validator->errors()->add('value', __('This contact value is not valid for the selected type.'));
                }
            },
        ];
    }
}
