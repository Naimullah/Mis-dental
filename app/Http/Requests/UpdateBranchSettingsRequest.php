<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBranchSettingsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'booking_buffer_minutes' => ['present', 'nullable', 'integer', 'between:0,120'],
            'online_booking_enabled' => ['present', 'nullable', 'boolean'],
            'room_conflict_checks' => ['present', 'nullable', 'boolean'],
            'local_calendar_code' => ['present', 'nullable', 'string', Rule::in(config('locale_options.calendars'))],
            'invoice_due_days' => ['present', 'nullable', 'integer', 'between:0,365'],
            'print_template_id' => ['present', 'nullable', 'integer', 'min:1'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
        ];
    }
}
