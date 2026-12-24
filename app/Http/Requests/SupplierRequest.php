<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class SupplierRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['supplier_code', 'country_code', 'legal_name', 'contact_name'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => str_ends_with($field, '_code') ? strtoupper(trim($value)) : SafeText::normalize($value)]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'supplier_code' => $this->isMethod('POST') ? ['required', 'string', 'regex:/\A[A-Z0-9._\/-]{1,40}\z/'] : ['missing'],
            'legal_name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'contact_name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'country_code' => ['required', 'string', 'regex:/\A[A-Z]{2}\z/'],
            'phone_e164' => ['nullable', 'string', 'regex:/\A\+[1-9][0-9]{1,14}\z/'],
            'email' => ['nullable', 'string', 'max:254', 'email:rfc', SafeText::rule()],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'status' => ['missing'],
            'deleted_at' => ['missing'],
            'payables' => ['missing'],
            'supplier_payables' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'supplier_code.regex' => __('Use up to 40 letters, digits, hyphens, underscores, dots or slashes.'),
            'phone_e164.regex' => __('Enter an international phone number starting with +.'),
            'email.email' => __('Enter a valid email address.'),
        ];
    }
}
