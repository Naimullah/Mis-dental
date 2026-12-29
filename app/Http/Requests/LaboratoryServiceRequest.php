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
        $rows = $this->input('translations');
        if (is_array($rows)) {
            foreach ($rows as $i => $row) {
                foreach (['display_name', 'description'] as $field) {
                    if (is_array($row) && is_string($row[$field] ?? null)) {
                        $text = SafeText::normalize($row[$field]);
                        $rows[$i][$field] = $text === '' ? null : $text;
                    }
                }
            }
            $this->merge(['translations' => $rows]);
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
            'translations' => ['sometimes', 'array', 'list'],
            'translations.*' => ['array:locale_code,display_name,description,state'],
            'translations.*.locale_code' => ['required', 'string', 'max:20', 'distinct:strict'],
            'translations.*.state' => ['sometimes', 'in:new,active,archived'],
            'translations.*.display_name' => ['bail', 'present', 'required_with:translations.*.description', 'nullable', 'string', 'max:180', SafeText::rule()],
            'translations.*.description' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace(["\r", "\n"], '', $value))) !== null) {
                    $fail($problem);
                }
            }],
            'lab_service_id' => ['missing'],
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
            'translations.*.display_name.required_with' => __('Enter a translated name for this description.'),
            'translations.*.locale_code.distinct' => __('Each language can appear only once.'),
        ];
    }
}
