<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class GoodsReceiptItemRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = array_fill_keys(['id', 'clinic_id', 'branch_id', 'goods_receipt_id', 'item_id', 'unit_cost_snapshot', 'status'], ['missing']);
        if ($this->isMethod('DELETE')) {
            return $rules + array_fill_keys(['purchase_order_item_id', 'lot_id', 'stock_location_id', 'quantity_base'], ['missing']);
        }

        return $rules + [
            'purchase_order_item_id' => $this->isMethod('POST') ? ['required', 'integer', 'min:1'] : ['missing'],
            'lot_id' => ['nullable', 'integer', 'min:1'],
            'stock_location_id' => ['required', 'integer', 'min:1'],
            'quantity_base' => ['bail', 'required', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A0+(?:\.0+)?\z/'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'purchase_order_item_id.*' => __('Choose a line of this receipt\'s order.'),
            'lot_id.*' => __('Choose a lot of this item.'),
            'stock_location_id.*' => __('Choose an active location in this branch.'),
            'quantity_base.*' => __('Enter a positive quantity with up to 14 whole digits and 4 decimal places.'),
        ];
    }
}
