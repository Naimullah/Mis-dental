<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class LaboratoryPaymentRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['payment_no', 'reason'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => SafeText::normalize($this->input($field))]);
            }
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $server = array_fill_keys(['id', 'clinic_id', 'laboratory_invoice_id', 'journal_entry_id', 'currency_code', 'status', 'created_by', 'deleted_at',
            'idempotency_key', 'payment_no', 'paid_at', 'amount', 'financial_account_id', 'expense_account_id', 'asset_account_id', 'accounting_date', 'reason'], ['missing']);
        $id = ['required', 'integer', 'min:1'];
        if ($this->routeIs('*.reverse')) {
            return ['reason' => ['bail', 'required', 'string', 'max:250', SafeText::rule()], 'accounting_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']] + $server;
        }
        if ($this->routeIs('*.post')) {
            return ['expense_account_id' => $id, 'asset_account_id' => $id] + $server;
        }
        $create = $this->isMethod('post') ? [
            'payment_no' => ['bail', 'required', 'string', 'max:40', SafeText::rule()],
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,80}\z/'],
        ] : [];

        return $create + [
            'financial_account_id' => $id, 'paid_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'amount' => ['bail', 'required', 'string', 'regex:/\A[0-9]{1,15}(?:\.[0-9]{1,4})?\z/'],
        ] + $server;
    }

    public function messages(): array
    {
        return ['*.missing' => __('This field cannot be changed here.'), 'amount.regex' => __('Enter a positive amount with up to four decimals.'),
            'paid_at.date_format' => __('Enter a valid payment time in UTC.'), 'payment_no.max' => __('Enter a payment number of up to 40 characters.'),
            'idempotency_key.regex' => __('Start a new payment and try again.')];
    }
}
