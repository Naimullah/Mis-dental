<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class StockLocationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $values = [];
        if (is_string($this->input('code'))) {
            $values['code'] = strtoupper(trim($this->input('code')));
        }
        foreach (['name', 'location_type'] as $field) {
            if (is_string($this->input($field))) {
                $values[$field] = SafeText::normalize($this->input($field));
            }
        }
        $this->merge($values);
    }

    public function rules(): array
    {
        return [
            'code' => $this->isMethod('POST') ? ['required', 'string', 'regex:/\A[A-Z0-9_.\/-]{1,40}\z/'] : ['missing'],
            'name' => ['required', 'string', 'max:180', SafeText::rule()],
            'location_type' => ['required', 'string', 'max:40', SafeText::rule()],
            'clinic_id' => ['missing'], 'branch_id' => ['missing'], 'status' => ['missing'],
            'deleted_at' => ['missing'], 'id' => ['missing'],
        ];
    }
}
