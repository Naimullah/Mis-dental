<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

class SaveClinicLicenseRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $number = $this->input('license_number');
        if (is_string($number)) {
            $this->merge(['license_number' => SafeText::normalize($number)]);
        }
        if ($this->input('expires_on') === '') {
            $this->merge(['expires_on' => null]);
        }
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            // Entity and type are chosen once; a mistake is fixed by adding a new license.
            'legal_entity_id' => $creating ? ['required', 'integer', 'min:1'] : ['missing'],
            'license_type_id' => $creating ? ['required', 'integer', 'min:1'] : ['missing'],
            'license_number' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'clinic_id' => ['missing'],
            'verification_status' => ['missing'],
            'document_storage_key' => ['missing'],
            'created_at' => ['missing'],
        ];
    }
}
