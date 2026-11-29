<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveClinicLegalEntityRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['legal_name', 'registration_number'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => SafeText::normalize($value)]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'country_code' => ['bail', 'required', 'string', 'size:2', Rule::exists('countries', 'iso2')],
            'legal_name' => ['bail', 'required', 'string', 'max:200', SafeText::rule()],
            'registration_number' => ['bail', 'nullable', 'string', 'max:120', SafeText::rule()],
            'registered_at' => ['nullable', 'date_format:Y-m-d'],
            'tax_identifier' => ['bail', 'sometimes', 'nullable', 'string', 'max:255', SafeText::rule()],
            'tax_identifier_encrypted' => ['missing'],
            'clinic_id' => ['missing'],
            'registration_status' => ['missing'],
        ];
    }
}
