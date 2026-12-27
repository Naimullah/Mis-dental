<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class DentalLaboratoryRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['code', 'country_code', 'name', 'contact_name', 'address_text', 'notes'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => str_ends_with($field, 'code') ? strtoupper(trim($value)) : SafeText::normalize($value)]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => $this->isMethod('POST') ? ['required', 'string', 'regex:/\A[A-Z0-9._\/-]{1,40}\z/'] : ['missing'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'supplier_id' => ['present', 'nullable', 'integer', 'min:1'],
            'country_code' => ['required', 'string', 'regex:/\A[A-Z]{2}\z/'],
            'phone_e164' => ['nullable', 'string', 'regex:/\A\+[1-9][0-9]{1,14}\z/'],
            'email' => ['nullable', 'string', 'max:254', 'email:rfc', SafeText::rule()],
            'contact_name' => ['bail', 'nullable', 'string', 'max:160', SafeText::rule()],
            'address_text' => ['bail', 'nullable', 'string', 'max:500', $this->linesRule()],
            'notes' => ['bail', 'nullable', 'string', 'max:2000', $this->linesRule()],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'status' => ['missing'],
            'created_at' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => __('Use up to 40 letters, digits, hyphens, underscores, dots or slashes.'),
            'phone_e164.regex' => __('Enter an international phone number starting with +.'),
            'email.email' => __('Enter a valid email address.'),
        ];
    }

    /** Safe text that may run over several lines. */
    private function linesRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ($problem = SafeText::problem(str_replace(["\r", "\n", "\t"], ' ', $value))) !== null) {
                $fail($problem);
            }
        };
    }
}
