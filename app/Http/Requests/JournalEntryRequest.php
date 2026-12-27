<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The number, status, source and posting fields are the service's alone. */
final class JournalEntryRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = [
            'legal_entity_id' => ['required', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'accounting_date' => ['required', 'date_format:Y-m-d'],
            'currency_code' => ['required', 'string', 'size:3'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
        foreach (['id', 'clinic_id', 'journal_no', 'source_module', 'source_event_key', 'status', 'created_by', 'posted_by', 'posted_at', 'created_at', 'reversal_of_id'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }
}
