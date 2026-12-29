<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class LaboratoryInvoiceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['invoice_no', 'reason'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => SafeText::normalize($value)]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $server = ['id' => ['missing'], 'clinic_id' => ['missing'], 'status' => ['missing'],
            'created_by' => ['missing'], 'approved_by' => ['missing'], 'created_at' => ['missing']];
        if ($this->routeIs('clinic.laboratory-invoices.void')) {
            return ['reason' => ['bail', 'required', 'string', 'max:500', SafeText::rule()], ...$server];
        }

        return [
            'laboratory_id' => ['required', 'integer', 'min:1'],
            'invoice_no' => ['bail', 'required', 'string', 'max:40', SafeText::rule()],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'currency_code' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/'],
            // A plain decimal string, so nothing is rounded before the currency is known.
            'total_amount' => ['bail', 'required', 'string', 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/'],
            ...$server,
        ];
    }

    public function messages(): array
    {
        return ['total_amount.regex' => __('Enter an amount greater than zero.')];
    }
}
