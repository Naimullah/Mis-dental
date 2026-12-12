<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

class SaveServiceCategoryTranslationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $name = $this->input('display_name');
        if (is_string($name)) {
            $this->merge(['display_name' => SafeText::normalize($name)]);
        }
    }

    /** Access is decided by the route and the service. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'display_name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'category_id' => ['missing'],
            'locale_code' => ['missing'],
        ];
    }

    public function attributes(): array
    {
        return ['display_name' => mb_strtolower(__('Display name'))];
    }
}
