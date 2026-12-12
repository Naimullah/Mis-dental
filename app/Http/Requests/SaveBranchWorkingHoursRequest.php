<?php

namespace App\Http\Requests;

use App\Enums\Weekday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveBranchWorkingHoursRequest extends FormRequest
{
    public const TIME = '/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/';

    public function rules(): array
    {
        return [
            // The whole week is sent at once; an empty list means closed every day.
            'shifts' => ['present', 'array', 'max:28'],
            'shifts.*' => ['array:weekday,opens_at,closes_at'],
            'shifts.*.weekday' => ['required', 'integer', Rule::in(Weekday::values())],
            'shifts.*.opens_at' => ['required', 'string', 'regex:'.self::TIME],
            'shifts.*.closes_at' => ['required', 'string', 'regex:'.self::TIME],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
        ];
    }

    /** Field names as the signed-in user's language shows them on the form. */
    public function attributes(): array
    {
        return array_map(fn (string $label): string => mb_strtolower(__($label)), [
            'shifts' => 'Branch working hours',
            'shifts.*.opens_at' => 'Opens at',
            'shifts.*.closes_at' => 'Closes at',
        ]);
    }
}
