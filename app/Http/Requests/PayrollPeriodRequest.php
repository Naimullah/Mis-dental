<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PayrollPeriodRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'legal_entity_id' => ['required', 'integer', 'min:1'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'payment_due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'id' => ['missing'], 'clinic_id' => ['missing'], 'status' => ['missing'], 'deleted_at' => ['missing'],
        ];
    }
}
