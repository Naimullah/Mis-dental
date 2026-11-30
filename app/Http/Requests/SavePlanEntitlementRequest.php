<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePlanEntitlementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'feature_code' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,63}\z/', Rule::in(array_keys(config('plan_features')))],
            'enabled' => ['required', 'boolean'],
            'limit_value' => ['nullable', 'integer', 'between:0,2147483647'],
            'id' => ['missing'],
            'plan_id' => ['missing'],
            'clinic_id' => ['missing'],
        ];
    }
}
