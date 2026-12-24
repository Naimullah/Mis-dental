<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AccountingPeriodRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'legal_entity_id' => ['required', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'clinic_id' => ['missing'], 'status' => ['missing'], 'closed_by' => ['missing'], 'closed_at' => ['missing'], 'deleted_at' => ['missing'], 'id' => ['missing'],
        ];
    }
}
