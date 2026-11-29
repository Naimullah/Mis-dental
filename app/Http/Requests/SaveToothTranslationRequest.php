<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

class SaveToothTranslationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $name = $this->input('display_name');
        if (is_string($name)) {
            $this->merge(['display_name' => SafeText::normalize($name)]);
        }
    }

    public function rules(): array
    {
        return [
            'display_name' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
        ];
    }
}
