<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveClinicUiTranslationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'locale_code' => ['required', 'string', 'max:20'],
            'translation_key' => ['required', 'string', 'max:160', Rule::in(array_keys(config('clinic_ui_translations')))],
            'message_text' => ['required', 'string', 'max:1000'],
            'clinic_id' => ['missing'],
            'review_status' => ['missing'],
            'reviewed_by_user_id' => ['missing'],
        ];
    }
}
