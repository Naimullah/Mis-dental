<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Create names a period and an employee; an edit may only change the deduction. */
final class PayrollRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('post');
        $rules = [
            'period_id' => $create ? ['required', 'integer', 'min:1'] : ['missing'],
            'employee_id' => $create ? ['required', 'integer', 'min:1'] : ['missing'],
            'deduction_snapshot' => ['nullable', 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/'],
        ];
        foreach (['id', 'clinic_id', 'currency_code', 'status', 'gross_snapshot', 'net_snapshot', 'approved_by', 'approved_at', 'prepared_by'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }
}
