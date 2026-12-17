<?php

namespace App\Http\Requests\Appointments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create (POST) books an appointment: patient, dentist, service, optional room, the local start (branch time zone),
 * an optional length, and either a pending hold or a direct confirmation; a walk-in starts now. Update (PUT) takes the
 * same without the patient, source and status, which are fixed. The reason is sensitive and needs its own permission,
 * checked in the service. Times are branch-local `Y-m-d H:i`; the service converts them to UTC.
 */
final class AppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $start = $this->input('starts_at_local');
        if (is_string($start)) {
            $this->merge(['starts_at_local' => str_replace('T', ' ', trim($start))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $walkIn = $create && $this->input('source') === 'walk_in';

        return [
            'patient_id' => $create ? ['bail', 'required', 'integer', 'min:1'] : ['prohibited'],
            'source' => $create ? ['bail', 'required', 'in:staff,walk_in'] : ['prohibited'],
            'status' => $create && ! $walkIn ? ['bail', 'required', 'in:pending,confirmed'] : ['prohibited'],
            'hold_minutes' => $create && $this->input('status') === 'pending' ? ['bail', 'nullable', 'integer', 'between:5,1440'] : ['prohibited'],
            'dentist_id' => ['bail', 'required', 'integer', 'min:1'],
            'clinic_service_id' => ['bail', 'required', 'integer', 'min:1'],
            'room_id' => ['nullable', 'integer', 'min:1'],
            'starts_at_local' => $walkIn ? ['prohibited'] : ['bail', 'required', 'date_format:Y-m-d H:i'],
            'duration_minutes' => ['nullable', 'integer', 'between:5,480', 'multiple_of:5'],
            'reason' => ['nullable', 'string', 'max:2000', 'regex:/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*\z/u'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'patient_id.prohibited' => __('The patient cannot be changed.'),
            'patient_id.*' => __('Select a valid patient.'),
            'source.prohibited' => __('The source cannot be changed.'),
            'source.*' => __('Select a valid booking source.'),
            'status.prohibited' => __('The status changes only through its own actions.'),
            'status.*' => __('Choose pending or confirmed.'),
            'hold_minutes.*' => __('Enter a hold of 5 to 1440 minutes.'),
            'dentist_id.*' => __('Select a valid dentist.'),
            'clinic_service_id.*' => __('Select a valid service.'),
            'room_id.*' => __('Select a valid room.'),
            'starts_at_local.prohibited' => __('A walk-in starts now.'),
            'starts_at_local.*' => __('Enter a valid start date and time.'),
            'duration_minutes.*' => __('Enter a length of 5 to 480 minutes, in steps of 5.'),
            'reason.*' => __('Enter a valid reason of at most 2000 characters.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected appointment fields were submitted.'));
                }
            },
        ];
    }
}
