<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class GoodsReceiptRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('receipt_no'))) {
            $this->merge(['receipt_no' => SafeText::normalize($this->input('receipt_no'))]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return array_fill_keys(['id', 'clinic_id', 'branch_id', 'supplier_id', 'status', 'received_at', 'received_by', 'deleted_at'], ['missing']) + [
            'purchase_order_id' => $this->routeIs('clinic.goods-receipts.store') ? ['required', 'integer', 'min:1'] : ['missing'],
            'receipt_no' => $this->routeIs('clinic.goods-receipts.store', 'clinic.goods-receipts.update')
                ? ['required', 'string', 'max:40', SafeText::rule()] : ['missing'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'receipt_no.*' => __('Enter a receipt number of up to 40 characters.'),
            'purchase_order_id.*' => __('Choose an eligible purchase order in this branch.'),
        ];
    }
}
