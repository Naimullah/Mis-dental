<?php

namespace App\Http\Requests\Finance;

use App\Policies\PaymentMethodPolicy;
use App\Services\Finance\PaymentMethodInput;
use Illuminate\Foundation\Http\FormRequest;

final class PaymentMethodRequest extends FormRequest
{
    public function authorize(PaymentMethodPolicy $policy): bool
    {
        return $policy->allows($this->user(), $this->route()->getActionMethod());
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.*' => __('Enter a valid, unused payment method code.'),
            'english_name.*' => __('Enter an English name of up to 160 characters.'),
            'is_active.*' => __('Select a valid payment method status.'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(PaymentMethodInput::normalize($this->only(['code', 'english_name'])));
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return PaymentMethodInput::rules($this->route()->getActionMethod());
    }
}
