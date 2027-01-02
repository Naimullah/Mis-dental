<?php

namespace App\Http\Requests;

use App\Policies\SubscriptionPaymentPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class SubscriptionPaymentRequest extends FormRequest
{
    public function authorize(SubscriptionPaymentPolicy $policy): bool
    {
        return $policy->allows($this->user(), $this->routeIs('*.store') ? 'create' : 'update');
    }

    /** @return array<string,string> */
    public static function registrationRules(): array
    {
        return [
            'payment_reference' => 'required|string|max:40|regex:/\A[A-Za-z0-9._:-]+\z/',
            'idempotency_key' => 'required|string|max:80|regex:/\A[A-Za-z0-9._:-]+\z/',
            'amount' => 'required|string|max:28',
            'currency_code' => 'required|string|regex:/\A[A-Z]{3}\z/',
        ];
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        $rules = $this->routeIs('*.store') ? self::registrationRules() : [];
        if (array_diff_key($this->except('_token', '_method'), $rules)) {
            throw ValidationException::withMessages(['payment' => __('Only the named payment action is allowed.')]);
        }

        return $rules;
    }
}
