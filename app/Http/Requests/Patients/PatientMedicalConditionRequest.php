<?php

namespace App\Http\Requests\Patients;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PatientMedicalConditionRequest extends FormRequest
{
    public function rules(): array
    {
        $create = $this->isMethod('post');

        return [
            'clinic_id' => ['missing'], 'patient_id' => ['missing'], 'recorded_by' => ['missing'], 'deleted_at' => ['missing'],
            'condition_id' => $create ? ['required', 'integer', 'min:1'] : ['missing'],
            'onset_on' => $create ? ['required', 'date_format:Y-m-d', 'before_or_equal:today'] : ['missing'],
            'status' => $create ? ['missing'] : ['required', Rule::in(['active', 'resolved', 'entered_in_error'])],
            'resolved_on' => $this->input('status') === 'resolved' ? ['required', 'date_format:Y-m-d', 'before_or_equal:today'] : ['prohibited'],
            'notes' => ['nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
        ];
    }
}
