<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Table 108. POST creates, PUT changes the position, end date and primary flag, PATCH ends on a date.
 * Permission is checked by the route and the service; the status is only ever set by a named action.
 */
class SaveEmployeeAssignmentRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        if ($this->isMethod('PATCH')) {
            return ['ends_on' => ['required', 'date_format:Y-m-d']];
        }

        $creating = $this->isMethod('POST');

        return [
            'branch_id' => $creating ? ['required', 'integer'] : ['missing'],
            'starts_on' => $creating ? ['required', 'date_format:Y-m-d'] : ['missing'],
            'position_id' => ['required', 'integer'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'is_primary' => ['required', 'boolean'],
            'status' => ['missing'],
            'clinic_id' => ['missing'],
            'employee_id' => ['missing'],
        ];
    }

    /**
     * Field names as the forms label them, for validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['branch_id' => mb_strtolower(__('Branch')), 'position_id' => mb_strtolower(__('Position')),
            'starts_on' => mb_strtolower(__('Starts on')), 'ends_on' => mb_strtolower(__('Ends on')),
            'is_primary' => mb_strtolower(__('Primary assignment'))];
    }
}
