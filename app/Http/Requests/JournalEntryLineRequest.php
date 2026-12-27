<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The entry comes from the address and the clinic from the route; neither is accepted as input. */
final class JournalEntryLineRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        // At most eleven whole digits, so that SQLite totals stay exact.
        $amount = ['nullable', 'regex:/\A\d{1,11}(\.\d{1,4})?\z/'];
        $rules = [
            'account_id' => ['required', 'integer', 'min:1'],
            'financial_account_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'debit' => $amount,
            'credit' => $amount,
            'description' => ['nullable', 'string', 'max:1000'],
        ];
        foreach (['id', 'clinic_id', 'journal_entry_id'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }
}
