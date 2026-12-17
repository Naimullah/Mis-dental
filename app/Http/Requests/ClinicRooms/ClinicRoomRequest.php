<?php

namespace App\Http\Requests\ClinicRooms;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) takes code, name, type and active flag. Update (PUT) takes name, type and active flag only: the
 * clinic, branch and code are fixed after creation and are rejected. Authorization is done by the route's
 * branch permission middleware and again in the service.
 */
final class ClinicRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if (is_string($this->input('code'))) {
            $merge['code'] = strtoupper(trim($this->input('code')));
        }
        if (is_string($this->input('room_type'))) {
            $merge['room_type'] = strtoupper(trim($this->input('room_type')));
        }
        $this->merge($merge);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $clinicId = (int) $this->route('clinic');

        return [
            'code' => $create
                ? ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z0-9][A-Z0-9_-]*\z/', Rule::unique('clinic_rooms', 'code')->where('clinic_id', $clinicId)]
                : ['prohibited'],
            'name' => ['bail', 'required', 'string', 'max:180', 'regex:/\A[^\x00-\x1F\x7F]*\S[^\x00-\x1F\x7F]*\z/u'],
            'room_type' => ['bail', 'required', 'string', Rule::in(config('clinic-rooms.room_types'))],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.unique' => __('This room code is already used in this clinic.'),
            'code.prohibited' => __('The room code cannot be changed.'),
            'code.*' => __('Enter a valid room code.'),
            'name.*' => __('Enter the room name.'),
            'room_type.*' => __('Select a valid room type.'),
            'is_active.*' => __('Select a valid room status.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected room fields were submitted.'));
                }
            },
        ];
    }
}
