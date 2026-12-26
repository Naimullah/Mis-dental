<?php

namespace App\Http\Requests\Finance;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class DoctorCommissionRequest extends FormRequest
{
    public function action(): string
    {
        return (string) str($this->route()?->getName())->afterLast('.');
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return match ($this->action()) {
            'accrue' => ['payment_allocation_id' => 'required|integer|min:1', 'contract_id' => 'required|integer|min:1', 'replaces_id' => 'nullable|integer|min:1'],
            'pay' => ['evidence' => ['required', 'string', 'max:200', SafeText::rule()]],
            'reverse' => ['reason' => ['required', 'string', 'max:500', SafeText::rule()], 'evidence' => ['nullable', 'string', 'max:200', SafeText::rule()]],
            'approve' => [],
            default => abort(404),
        };
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_diff_key($this->except('_token', '_method'), $this->rules())) {
                $validator->errors()->add('commission', __('Unexpected commission field.'));
            }
        }];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['reason.required' => __('Enter a reversal reason.'), 'evidence.required' => __('Provide a payment or recovery reference.'),
            'contract_id.*' => __('Choose a matching allocation, dentist and approved contract.'),
            'payment_allocation_id.*' => __('Choose a matching allocation, dentist and approved contract.')];
    }
}
