<?php

namespace App\Http\Requests;

use App\Enums\BranchLocaleAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBranchSupportedLocaleRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::enum(BranchLocaleAction::class)],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'locale_code' => ['missing'],
        ];
    }
}
