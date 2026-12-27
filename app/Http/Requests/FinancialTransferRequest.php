<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The number, currencies, rate, status and journal entry are the service's alone. Access is checked there. */
final class FinancialTransferRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = [];
        if ($this->routeIs('*.store', '*.update')) {
            $amount = 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/';
            $rules = [
                'from_account_id' => ['required', 'integer', 'min:1'],
                'to_account_id' => ['required', 'integer', 'min:1'],
                'from_amount' => ['bail', 'required', $amount],
                'to_amount' => ['bail', 'nullable', $amount],
                'transferred_on' => ['required', 'date_format:Y-m-d'],
                'idempotency_key' => $this->routeIs('*.store') ? ['required', 'string', 'max:160'] : ['missing'],
            ];
        } elseif ($this->routeIs('*.cancel', '*.reverse')) {
            $rules = ['reason' => ['required', 'string', 'max:500']];
        }
        foreach (['id', 'clinic_id', 'transfer_no', 'from_currency_code', 'to_currency_code', 'exchange_rate_snapshot', 'journal_entry_id', 'status', 'transferred_at'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['from_amount.*' => __('Enter an amount greater than zero.'), 'to_amount.*' => __('Enter an amount greater than zero.')];
    }
}
