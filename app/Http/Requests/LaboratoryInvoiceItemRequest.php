<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

/** A line is always saved whole. The line total is calculated by the server. */
final class LaboratoryInvoiceItemRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($value = $this->input('description'))) {
            $value = SafeText::normalize($value);
            $this->merge(['description' => $value === '' ? null : $value]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'case_id' => ['bail', 'required', 'integer', 'min:1'],
            // Line breaks are allowed; other control and direction-override characters are refused.
            'description' => ['bail', 'nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace(["\r", "\n", "\t"], ' ', $value))) !== null) {
                    $fail($problem);
                }
            }],
            'quantity' => ['bail', 'required', 'regex:/\A[0-9]{1,6}(\.[0-9]{1,4})?\z/', 'gt:0'],
            'unit_cost' => ['bail', 'required', 'regex:/\A[0-9]{1,11}(\.[0-9]{1,4})?\z/'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'laboratory_invoice_id' => ['missing'],
            'line_total' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.regex' => __('Enter a quantity above zero, with up to four decimals.'),
            'quantity.gt' => __('Enter a quantity above zero, with up to four decimals.'),
            'unit_cost.regex' => __('Enter a price of zero or more, with up to four decimals.'),
        ];
    }
}
