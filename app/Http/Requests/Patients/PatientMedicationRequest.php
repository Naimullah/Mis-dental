<?php

namespace App\Http\Requests\Patients;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create (POST) needs name, dose, frequency and start date; update (PUT) may send dose, frequency, start date
 * and, for a stopped medication, the end date. The name is fixed after creation. Status, recorder and clinic
 * fields are never accepted: status changes only through the named actions.
 */
final class PatientMedicationRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $required = $create ? ['required'] : ['sometimes', 'required'];

        return [
            'medication_name' => $create ? ['required', 'string', 'max:180', SafeText::rule()] : ['prohibited'],
            'dose_text' => [...$required, 'string', 'max:500', SafeText::rule()],
            'frequency_text' => [...$required, 'string', 'max:500', SafeText::rule()],
            'started_on' => [...$required, 'date_format:Y-m-d'],
            'ended_on' => $create ? ['prohibited'] : ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'medication_name.required' => __('Enter the medication.'),
            'medication_name.prohibited' => __('The medication name cannot be changed. Mark this entry as entered in error and record a new one.'),
            'dose_text.required' => __('Enter the dose.'),
            'frequency_text.required' => __('Enter how often it is taken.'),
            'started_on.required' => __('Enter the start date.'),
            'started_on.date_format' => __('Enter a valid date.'),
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
                foreach (['started_on', 'ended_on'] as $field) {
                    $value = $input[$field] ?? null;
                    if (is_string($value) && ! $validator->errors()->has($field) && ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
                        $validator->errors()->add($field, __('Enter a valid date.'));
                    }
                }
            },
        ];
    }
}
