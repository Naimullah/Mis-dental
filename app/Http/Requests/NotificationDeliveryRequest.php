<?php

namespace App\Http\Requests;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Policies\NotificationDeliveryPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class NotificationDeliveryRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(NotificationDeliveryPolicy $policy): bool
    {
        $branch = $this->route('branch');
        $clinic = $this->route('clinic');

        return $branch instanceof ClinicBranch && $clinic instanceof Clinic && (int) $branch->clinic_id === (int) $clinic->id
            && ($policy->abilities($this->user(), $branch)[$this->action()] ?? false);
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $appointment = 'required|string|max:40';
        $rules = match ($this->action()) {
            'queue' => [
                'appointment_no' => $appointment,
                'event_code' => ['required','string',Rule::in(config()->array('notification-templates.events'))],
                'channel' => ['required','string',Rule::in(config()->array('notification-templates.channels'))],
                'request_key' => 'required|uuid',
            ],
            'accept' => ['appointment_no' => $appointment],
            'fail' => ['error_code' => 'required|string|in:unreachable,rejected,timeout'],
            default => [],
        };
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['delivery' => __('Check the delivery fields.')]);
        }

        return $rules;
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['*' => __('Check the delivery fields.')];
    }
}
