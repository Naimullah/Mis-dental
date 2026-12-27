<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class LaboratoryServiceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['code', 'currency_code', 'name'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => str_ends_with($field, 'code') ? strtoupper(trim($value)) : SafeText::normalize($value)]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'code' => $create ? ['required', 'string', 'regex:/\A[A-Z0-9._\/-]{1,40}\z/'] : ['missing'],
            'laboratory_id' => $create ? ['required', 'integer', 'min:1'] : ['missing'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'default_price' => ['bail', 'required', 'regex:/\A[0-9]{1,11}(\.[0-9]{1,4})?\z/'],
            'currency_code' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'is_active' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => __('Use up to 40 letters, digits, hyphens, underscores, dots or slashes.'),
            'default_price.regex' => __('Enter a price of zero or more, with up to four decimals.'),
        ];
    }
}
