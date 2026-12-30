<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class StockTransactionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('transaction_no'))) {
            $this->merge(['transaction_no' => mb_strtoupper(SafeText::normalize($this->input('transaction_no')))]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return array_fill_keys(['id', 'clinic_id', 'branch_id', 'transaction_type', 'goods_receipt_id', 'transfer_id',
            'treatment_usage_id', 'posted_at', 'posted_by', 'reversal_of_id', 'status', 'deleted_at', 'lines', 'quantity_delta_base'], ['missing']) + [
                'transaction_no' => $this->routeIs('clinic.stock-transactions.store', 'clinic.stock-transactions.update')
                    ? ['bail', 'required', 'string', 'max:40', SafeText::rule()] : ['missing'],
            ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'transaction_no.*' => __('Enter a transaction number of up to 40 characters.'),
        ];
    }
}
