<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

/** Create takes the whole line; update takes only the fields being changed. */
final class LaboratoryCaseItemRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($value = $this->input('description'))) {
            $value = SafeText::normalize($value);
            $this->merge(['description' => $value === '' ? null : $value]);
        }
        if (is_string($value = $this->input('currency_code'))) {
            $this->merge(['currency_code' => strtoupper(trim($value))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $sometimes = $this->isMethod('POST') ? [] : ['sometimes'];

        return [
            'lab_service_id' => ['bail', ...$sometimes, 'required', 'integer', 'min:1'],
            // Line breaks are allowed; other control and direction-override characters are refused.
            'description' => ['bail', ...$sometimes, 'nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace(["\r", "\n", "\t"], ' ', $value))) !== null) {
                    $fail($problem);
                }
            }],
            'quantity' => ['bail', ...$sometimes, 'required', 'regex:/\A[0-9]{1,6}(\.[0-9]{1,4})?\z/', 'gt:0'],
            'quoted_unit_cost' => ['bail', ...$sometimes, 'required', 'regex:/\A[0-9]{1,11}(\.[0-9]{1,4})?\z/'],
            'currency_code' => ['bail', ...$sometimes, 'required', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'case_id' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.regex' => __('Enter a quantity above zero, with up to four decimals.'),
            'quantity.gt' => __('Enter a quantity above zero, with up to four decimals.'),
            'quoted_unit_cost.regex' => __('Enter a price of zero or more, with up to four decimals.'),
        ];
    }
}
