<?php

namespace App\Http\Requests\Patients;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The end date is the only input of the stop action. */
final class StopPatientMedicationRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['ended_on' => ['required', 'date_format:Y-m-d']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'ended_on.required' => __('Enter the end date.'),
            'ended_on.date_format' => __('Enter a valid date.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected medication fields were submitted.'));
                }
                $value = $input['ended_on'] ?? null;
                if (is_string($value) && ! $validator->errors()->has('ended_on') && ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
                    $validator->errors()->add('ended_on', __('Enter a valid date.'));
                }
            },
        ];
    }
}
