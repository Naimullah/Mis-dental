<?php

namespace App\Http\Requests;

use App\Enums\ClinicContactType;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveClinicContactRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $value = $this->input('contact_value');
        if (is_string($value)) {
            $this->merge(['contact_value' => SafeText::normalize($value)]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'contact_type' => ['required', 'string', Rule::enum(ClinicContactType::class)],
            'contact_value' => ['bail', 'required', 'string', 'max:512', SafeText::rule()],
            'is_primary' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'clinic_id' => ['missing'],
            'normalized_value' => ['missing'],
        ];
    }
}
