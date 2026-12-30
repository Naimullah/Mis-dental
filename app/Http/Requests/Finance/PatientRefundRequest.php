<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create takes the payment, the optional invoice, the account, amount, reason and the form's key; update takes the
 * account, amount and reason; the state buttons take nothing. Number, state, patient, currency and approver are never
 * accepted. Authorization is done in the service.
 */
final class PatientRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();
        if (! str_ends_with($route, '.store') && ! str_ends_with($route, '.update')) {
            return [];
        }

        return (str_ends_with($route, '.store') ? [
            'payment_id' => ['bail', 'required', 'integer', 'min:1'],
            'invoice_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'idempotency_key' => ['bail', 'required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,80}\z/'],
        ] : []) + [
            'financial_account_id' => ['bail', 'required', 'integer', 'min:1'],
            // Above zero, at most 11 integer digits and 4 decimals, never exponent notation.
            'amount' => ['bail', 'required', 'regex:/\A(?=[\d.]*[1-9])\d{1,11}(\.\d{1,4})?\z/'],
            'reason' => ['bail', 'required', 'string', 'max:500', 'regex:/\A[^\x00]*[^\x00\s\x{00A0}][^\x00]*\z/u'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'payment_id.*' => __('Choose a posted payment of this branch.'),
            'invoice_id.*' => __('Choose an invoice this payment was allocated to.'),
            'financial_account_id.*' => __('Choose an available account in the payment currency.'),
            'idempotency_key.*' => __('This form was already used. Start a new refund.'),
            'amount.*' => __('Enter an amount above zero.'),
            'reason.*' => __('Enter the reason (at most 500 characters).'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->query() !== [] || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected refund fields were submitted.'));
                }
            },
        ];
    }
}
