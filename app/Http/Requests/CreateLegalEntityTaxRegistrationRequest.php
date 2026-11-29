<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class CreateLegalEntityTaxRegistrationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $type = $this->input('tax_type');
        if (is_string($type)) {
            $this->merge(['tax_type' => Str::lower(Str::trim($type))]);
        }
    }

    public function rules(): array
    {
        return [
            'tax_type' => ['required', 'string', 'max:40', 'regex:/\A[a-z][a-z0-9_]*\z/'],
            'tax_number' => ['bail', 'required', 'string', 'max:255', SafeText::rule()],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'clinic_id' => ['missing'],
            'legal_entity_id' => ['missing'],
            'tax_number_encrypted' => ['missing'],
        ];
    }
}
