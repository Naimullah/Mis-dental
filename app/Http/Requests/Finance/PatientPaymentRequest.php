<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class PatientPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $edit = ['amount' => ['required', 'regex:/^\d{1,15}(\.\d{1,12})?$/D'], 'external_reference' => 'nullable|string|max:40'];

        return match ($this->route()->getActionMethod()) {
            'store' => $edit + ['patient_id' => 'required|integer|min:1', 'financial_account_id' => 'required|integer|min:1', 'payment_method' => 'required|string|max:40', 'idempotency_key' => 'required|string|max:80'],
            'update' => $edit,
            'reverse' => ['reversal_reason' => ['required', 'string', 'max:2000', 'regex:/^[^\x00]+$/D']],
            default => []
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function ($validator) {
            if (array_diff_key($this->except('_token', '_method'), $this->rules())) {
                $validator->errors()->add('payment', __('Unexpected payment field.'));
            }
        }];
    }
}
