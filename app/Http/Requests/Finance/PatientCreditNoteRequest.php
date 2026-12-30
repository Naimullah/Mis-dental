<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create takes the invoice, amount and optional reason; update takes the amount and reason; the state buttons take
 * nothing. Number, state, patient, currency and approver are never accepted. Authorization is done in the service.
 */
final class PatientCreditNoteRequest extends FormRequest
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

        return (str_ends_with($route, '.store') ? ['invoice_id' => ['bail', 'required', 'integer', 'min:1']] : []) + [
            // Above zero, at most 11 integer digits and 4 decimals, never exponent notation.
            'amount' => ['bail', 'required', 'regex:/\A(?=[\d.]*[1-9])\d{1,11}(\.\d{1,4})?\z/'],
            'reason' => ['bail', 'nullable', 'string', 'max:500', 'regex:/\A[^\x00]*[^\x00\s\x{00A0}][^\x00]*\z/u'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'invoice_id.*' => __('Choose an issued invoice.'),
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
                    $validator->errors()->add('request', __('Unexpected credit note fields were submitted.'));
                }
            },
        ];
    }
}
