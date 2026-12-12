<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

class SavePositionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('title'))) {
            $this->merge(['title' => SafeText::normalize($this->input('title'))]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'department_id' => ['missing'],
            'is_active' => ['missing'],
        ];
    }

    public function attributes(): array
    {
        return ['title' => mb_strtolower(__('Position title'))];
    }
}
