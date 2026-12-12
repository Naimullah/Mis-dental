<?php

namespace App\Http\Requests;

use App\Models\ClinicSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateClinicSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'online_booking_enabled' => ['required', 'boolean'],
            'patient_portal_enabled' => ['required', 'boolean'],
            'appointment_buffer_minutes' => ['required', 'integer', 'between:0,120'],
            'default_dental_numbering_code' => ['required', 'string', 'max:32'],
            'default_paper_size' => ['required', Rule::in(ClinicSetting::PAPER_SIZES)],
            'clinic_id' => ['missing'],
            'cross_branch_patient_access_enabled' => ['missing'],
            'require_patient_grant' => ['missing'],
        ];
    }

    public function attributes(): array
    {
        return [
            'online_booking_enabled' => mb_strtolower(__('Online booking')),
            'patient_portal_enabled' => mb_strtolower(__('Patient portal')),
            'appointment_buffer_minutes' => mb_strtolower(__('Appointment buffer (minutes)')),
            'default_dental_numbering_code' => mb_strtolower(__('Default dental numbering system')),
            'default_paper_size' => mb_strtolower(__('Default paper size')),
        ];
    }
}
