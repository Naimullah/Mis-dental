<?php

namespace App\Http\Requests\DentistSchedules;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create (POST) takes dentist, weekday (ISO 1-7), times, slot, dates and optional room. Update (PUT) takes the same
 * without dentist and weekday, which are fixed after creation and rejected. The status is never submitted: it changes
 * only through the activate and deactivate actions. Authorization is done by the route's branch permission
 * middleware and again in the service, which also checks the dentist, room, branch hours and overlaps.
 */
final class DentistScheduleRequest extends FormRequest
{
    private const TIME = '/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'dentist_id' => $create ? ['bail', 'required', 'integer', 'min:1'] : ['prohibited'],
            'weekday' => $create ? ['bail', 'required', 'integer', 'between:1,7'] : ['prohibited'],
            'starts_at_local' => ['bail', 'required', 'string', 'regex:'.self::TIME],
            'ends_at_local' => ['bail', 'required', 'string', 'regex:'.self::TIME],
            'slot_minutes' => ['bail', 'required', 'integer', 'between:5,120', 'multiple_of:5'],
            'effective_from' => ['bail', 'required', 'date_format:Y-m-d'],
            'effective_to' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'room_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'dentist_id.prohibited' => __('The dentist cannot be changed.'),
            'dentist_id.*' => __('Select a valid dentist.'),
            'weekday.prohibited' => __('The weekday cannot be changed.'),
            'weekday.*' => __('Select a valid weekday.'),
            'starts_at_local.*' => __('Enter a valid start time.'),
            'ends_at_local.*' => __('Enter a valid end time.'),
            'slot_minutes.*' => __('Enter a slot length of 5 to 120 minutes, in steps of 5.'),
            'effective_from.*' => __('Enter a valid start date.'),
            'effective_to.*' => __('Enter a valid end date that is not before the start date.'),
            'room_id.*' => __('Select a valid room.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected schedule fields were submitted.'));

                    return;
                }
                if ($validator->errors()->hasAny(['starts_at_local', 'ends_at_local', 'slot_minutes'])) {
                    return;
                }
                $start = $this->minutes((string) $this->input('starts_at_local'));
                $end = $this->minutes((string) $this->input('ends_at_local'));
                if ($start >= $end) {
                    $validator->errors()->add('ends_at_local', __('The end time must be after the start time.'));
                } elseif (($end - $start) % (int) $this->input('slot_minutes') !== 0) {
                    $validator->errors()->add('slot_minutes', __('The slot length must divide the period exactly.'));
                }
            },
        ];
    }

    private function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
