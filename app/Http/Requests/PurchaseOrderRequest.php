<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class PurchaseOrderRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('po_no'))) {
            $this->merge(['po_no' => SafeText::normalize($this->input('po_no'))]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = array_fill_keys(['id', 'clinic_id', 'branch_id', 'status', 'approved_by', 'created_at', 'deleted_at'], ['missing']);
        if (! $this->routeIs('clinic.purchase-orders.store', 'clinic.purchase-orders.update')) {
            return $rules + array_fill_keys(['po_no', 'ordered_at', 'supplier_id', 'currency_code'], ['missing']);
        }

        return $rules + [
            'po_no' => $this->isMethod('POST') ? ['required', 'string', 'max:40', SafeText::rule()] : ['missing'],
            'ordered_at' => ['required', 'date_format:Y-m-d\TH:i:s,Y-m-d\TH:i'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'po_no.*' => __('Enter an order number of up to 40 characters.'),
            'ordered_at.*' => __('Enter a valid order date and time in UTC.'),
            'supplier_id.*' => __('Choose an active supplier in this clinic.'),
            'currency_code.*' => __('Choose an active currency.'),
        ];
    }
}
