<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StockTransactionLineRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        return array_fill_keys(['id', 'clinic_id', 'branch_id', 'transaction_id', 'posted_at', 'posted_by', 'status', 'deleted_at', 'currency_code', 'transaction_type', 'reversal_of_id'], ['missing']) + [
            'item_id' => ['required', 'integer', 'min:1'],
            'lot_id' => ['nullable', 'integer', 'min:1'],
            'stock_location_id' => ['required', 'integer', 'min:1'],
            'expected_currency' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'quantity_delta_base' => ['bail', 'required', 'regex:/\A-?[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A-?0+(?:\.0+)?\z/'],
            'unit_cost_snapshot' => ['required', 'regex:/\A[0-9]{1,15}(?:\.[0-9]{1,4})?\z/'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'expected_currency.*' => __('Check the branch currency and re-enter the unit cost.'),
            'item_id.*' => __('Choose an active item in this clinic.'),
            'lot_id.*' => __('Choose an available lot for this item and location.'),
            'stock_location_id.*' => __('Choose an active stock location in this branch.'),
            'quantity_delta_base.*' => __('Enter a nonzero signed quantity with up to 14 whole digits and 4 decimal places.'),
            'unit_cost_snapshot.*' => __('Enter a nonnegative unit cost with up to 15 whole digits and 4 decimal places.'),
        ];
    }
}
