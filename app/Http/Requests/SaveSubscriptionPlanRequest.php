<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SaveSubscriptionPlanRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => SafeText::normalize($this->input('name'))]);
        }

        if ($this->isMethod('POST') && is_string($this->input('code'))) {
            $this->merge(['code' => Str::upper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => $this->isMethod('POST')
                ? ['required', 'string', 'regex:/\A[A-Z0-9][A-Z0-9-]{0,31}\z/', Rule::unique('subscription_plans')]
                : ['missing'],
            'name' => ['required', 'string', 'max:160', SafeText::rule()],
            'status' => ['missing'],
            'clinic_id' => ['missing'],
            'id' => ['missing'],
            'created_at' => ['missing'],
        ];
    }
}
