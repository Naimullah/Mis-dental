<?php

namespace App\Http\Requests;

use App\Enums\ClinicAddressType;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveClinicAddressRequest extends FormRequest
{
    private const TEXT = ['locality_name', 'street_address', 'building', 'postal_code', 'landmark'];

    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (self::TEXT as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $value = SafeText::normalize($value);
                $clean[$field] = $value === '' && ! in_array($field, ['locality_name', 'street_address'], true) ? null : $value;
            }
        }
        foreach (['latitude', 'longitude', 'administrative_area_id'] as $field) {
            if ($this->input($field) === '') {
                $clean[$field] = null;
            }
        }

        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'address_type' => ['required', Rule::in(ClinicAddressType::values())],
            'country_code' => ['bail', 'required', 'string', 'size:2', Rule::exists('countries', 'iso2')],
            'administrative_area_id' => ['nullable', 'integer', 'min:1'],
            'locality_name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'street_address' => ['bail', 'required', 'string', 'max:255', SafeText::rule()],
            'building' => ['bail', 'nullable', 'string', 'max:120', SafeText::rule()],
            'postal_code' => ['bail', 'nullable', 'string', 'max:20', SafeText::rule()],
            'landmark' => ['bail', 'nullable', 'string', 'max:160', SafeText::rule()],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'decimal:0,6', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'decimal:0,6', 'required_with:latitude'],
            'clinic_id' => ['missing'],
            'created_at' => ['missing'],
        ];
    }
}
