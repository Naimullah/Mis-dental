<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PurchaseOrderItemRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = array_fill_keys(['id', 'clinic_id', 'branch_id', 'purchase_order_id', 'deleted_at', 'currency_code', 'status', 'approved_by'], ['missing']);
        if (! $this->routeIs('clinic.purchase-order-items.store', 'clinic.purchase-order-items.update')) {
            return $rules + array_fill_keys(['item_id', 'quantity', 'unit_cost_snapshot', 'expected_on'], ['missing']);
        }

        return $rules + [
            'item_id' => $this->isMethod('POST') ? ['required', 'integer', 'min:1'] : ['missing'],
            'quantity' => ['bail', 'required', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A0+(?:\.0+)?\z/'],
            'unit_cost_snapshot' => ['required', 'regex:/\A[0-9]{1,15}(?:\.[0-9]{1,4})?\z/'],
            'expected_on' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'item_id.*' => __('Choose an active item in this clinic.'),
            'quantity.*' => __('Enter a positive quantity with up to 14 whole digits and 4 decimal places.'),
            'unit_cost_snapshot.*' => __('Enter a nonnegative unit cost with up to 15 whole digits and 4 decimal places.'),
            'expected_on.*' => __('Enter a valid delivery date.'),
        ];
    }
}
