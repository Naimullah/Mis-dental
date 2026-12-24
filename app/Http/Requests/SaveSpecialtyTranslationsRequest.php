<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveSpecialtyTranslationsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'translations' => ['required', 'array'],
            'translations.*.display_name' => ['required', 'string', 'max:140'],
            'translations.*.description' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
