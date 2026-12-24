<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;

final class PaymentAllocationRequest extends FormRequest
{
    public function rules(): array
    {
        $amount = ['applied_amount' => ['required', 'regex:/^\d{1,15}(\.\d{1,12})?$/D']];

        return $amount + ($this->isMethod('post')
            ? ['payment_id' => 'required|integer|min:1', 'invoice_id' => 'required|integer|min:1']
            : ['reason' => ['required', 'string', 'max:500', 'regex:/[^\s]/u', 'not_regex:/\x00/']]);
    }

    public function messages(): array
    {
        return [
            'applied_amount.*' => __('Enter a positive allocation amount.'),
            'reason.*' => __('Enter a correction reason of up to 500 characters.'),
            'payment_id.*' => __('Choose a matching receipt and invoice.'),
            'invoice_id.*' => __('Choose a matching receipt and invoice.'),
        ];
    }

    public function after(): array
    {
        return [function ($validator) {
            if (array_diff_key($this->except('_token', '_method'), $this->rules())) {
                $validator->errors()->add('allocation', __('Unexpected allocation field.'));
            }
        }];
    }
}
