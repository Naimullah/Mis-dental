<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

class StoreGenderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:40', 'regex:/\A[a-z][a-z0-9_]*\z/', 'unique:genders,code'],
            'english_name' => ['required', 'string', 'max:160', SafeText::rule()],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.unique' => __('This gender code already exists.'),
            'code.regex' => __('Start with a lowercase letter and use only lowercase letters, digits, and underscores.'),
            '*.required' => __('The :attribute field is required.'),
            '*.string' => __('The :attribute field must be text.'),
            '*.max' => __('The :attribute field must not be longer than :max characters.'),
            'code.missing' => __('The code cannot be changed.'),
            'is_active.boolean' => __('Choose a valid status.'),
        ];
    }

    public function attributes(): array
    {
        return ['code' => __('Code'), 'english_name' => __('English name'), 'is_active' => __('Status')];
    }
}
