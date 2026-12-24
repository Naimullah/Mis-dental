<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class InventoryCategoryRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $clean = [];
        if (is_string($this->input('code'))) {
            $clean['code'] = strtoupper(trim($this->input('code')));
        }
        if (is_string($this->input('name'))) {
            $clean['name'] = SafeText::normalize($this->input('name'));
        }
        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'code' => ['bail', 'required', 'string', 'max:40', SafeText::rule()],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'clinic_id' => ['missing'], 'is_active' => ['missing'], 'deleted_at' => ['missing'], 'id' => ['missing'],
        ];
    }
}
