<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The expense, currency, status and journal entry are the service's alone. Access is checked there. */
final class ExpensePaymentRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = [];
        if ($this->routeIs('*.store', '*.update')) {
            $rules = [
                'financial_account_id' => ['required', 'integer', 'min:1'],
                'amount' => ['bail', 'required', 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/'],
                'paid_on' => ['required', 'date_format:Y-m-d'],
                'idempotency_key' => $this->routeIs('*.store') ? ['required', 'string', 'max:80'] : ['missing'],
            ];
        } elseif ($this->routeIs('*.cancel', '*.reverse')) {
            $rules = ['reason' => ['required', 'string', 'max:500']];
        }
        foreach (['id', 'clinic_id', 'expense_id', 'currency_code', 'status', 'paid_at', 'journal_entry_id'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['amount.*' => __('Enter an amount greater than zero.')];
    }
}
