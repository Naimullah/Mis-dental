<?php

namespace App\Http\Requests\Appointments;

use App\Models\Branches\ClinicBranch;
use App\Policies\AppointmentHoldPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AppointmentHoldRequest extends FormRequest
{
    public function authorize(AppointmentHoldPolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch || ! $this->user()) {
            return false;
        }
        $action = $this->isMethod('POST') ? 'create' : ($this->routeIs('clinic.appointment_holds.convert') ? 'convert' : 'update');
        $policy->authorize($this->user(), $branch, $action);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $start = $this->input('starts_at_local');
        if (is_string($start)) {
            $this->merge(['starts_at_local' => str_replace('T', ' ', trim($start))]);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $id = ['bail', 'required', 'integer', 'min:1'];
        if ($this->isMethod('POST')) {
            return [
                'patient_id' => $id,
                'dentist_id' => $id,
                'room_id' => ['nullable', 'integer', 'min:1'],
                'starts_at_local' => ['bail', 'required', 'date_format:Y-m-d H:i'],
                'duration_minutes' => ['bail', 'required', 'integer', 'between:5,480', 'multiple_of:5'],
                'hold_minutes' => ['nullable', 'integer', 'between:5,1440'],
            ];
        }

        return $this->routeIs('clinic.appointment_holds.convert') ? ['clinic_service_id' => $id] : [];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'patient_id.*' => __('Select a valid patient.'),
            'dentist_id.*' => __('Select a valid dentist.'),
            'room_id.*' => __('Select a valid room.'),
            'clinic_service_id.*' => __('Select a valid service.'),
            'starts_at_local.*' => __('Enter a valid start date and time.'),
            'duration_minutes.*' => __('Enter a length of 5 to 480 minutes, in steps of 5.'),
            'hold_minutes.*' => __('Enter a hold of 5 to 1440 minutes.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                $validator->errors()->add('request', __('Unexpected appointment hold fields were submitted.'));
            }
        }];
    }
}
