<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeSubscriptionPlanStatusRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['active', 'retired'])],
            'code' => ['missing'],
            'name' => ['missing'],
            'clinic_id' => ['missing'],
        ];
    }
}
