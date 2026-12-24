<?php

namespace App\Http\Requests;

use App\Enums\ClinicLocaleAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateClinicSupportedLocaleRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::enum(ClinicLocaleAction::class)],
            'clinic_id' => ['missing'],
            'locale_code' => ['missing'],
        ];
    }
}
