<?php

namespace App\Http\Requests;

use App\Enums\RecurringFrequency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The clinic comes from the route. Whether a branch, category and currency may be used is the service's job. */
final class RecurringExpenseRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:180'],
            'expected_amount' => ['required', 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/'],
            'currency_code' => ['required', 'string', 'size:3'],
            'frequency' => ['required', Rule::enum(RecurringFrequency::class)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'next_due_on' => ['required', 'date_format:Y-m-d'],
            'is_active' => ['required', 'boolean'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }
}
