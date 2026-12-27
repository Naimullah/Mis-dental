<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The number, amount, currency, status and journal entry are the service's alone. */
final class PayrollPaymentRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('post');
        $rules = [
            'financial_account_id' => ['required', 'integer', 'min:1'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'payroll_id' => $create ? ['required', 'integer', 'min:1'] : ['missing'],
            'idempotency_key' => $create ? ['required', 'string', 'max:80'] : ['missing'],
        ];
        foreach (['id', 'clinic_id', 'payment_no', 'amount', 'currency_code', 'status', 'paid_at', 'journal_entry_id'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }
}
