<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreClinicSubscriptionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'min:1'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'expires_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
            'grace_until' => ['nullable', 'date_format:Y-m-d\TH:i', 'after_or_equal:expires_at'],
            'auto_renew' => ['sometimes', 'required', 'boolean'],
            'replace_id' => ['nullable', 'integer', 'min:1'],
            // A transition ends an existing term early, so it has to say why.
            'reason' => ['nullable', 'required_with:replace_id', 'string', 'max:500'],
            'clinic_id' => ['missing'],
            'status' => ['missing'],
        ];
    }
}
