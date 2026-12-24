<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ChartOfAccountRequest extends FormRequest
{
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:40', 'regex:/\A[A-Z0-9_-]+\z/'],
            'name' => ['required', 'string', 'max:180'], 'parent_id' => ['nullable', 'integer', 'min:1'],
            'account_class' => ['required', Rule::in(['asset', 'liability', 'equity', 'revenue', 'expense'])],
            'normal_balance' => ['required', Rule::in(['debit', 'credit'])], 'is_active' => ['required', 'boolean'],
            'clinic_id' => ['missing'], 'id' => ['missing'], 'deleted_at' => ['missing']];
    }
}
