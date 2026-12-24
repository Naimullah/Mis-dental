<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewClinicUiTranslationRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'clinic_id' => ['missing'],
            'deleted_at' => ['missing'],
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'version' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'reviewed_by_user_id' => ['missing'],
            'message_text' => ['missing'],
        ];
    }
}
