<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Policies\NotificationTemplatePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class NotificationTemplateRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(NotificationTemplatePolicy $policy): bool
    {
        $clinic = $this->route('clinic');

        return $clinic instanceof Clinic && $policy->allows($this->user(), $clinic, $this->action());
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = in_array($this->action(), ['create', 'update'], true) ? [
            'event_code' => ['required', 'string', 'max:40', Rule::in(config()->array('notification-templates.events'))],
            'channel' => ['required', 'string', 'max:40', Rule::in(config()->array('notification-templates.channels'))],
            'locale_code' => 'required|string|max:20',
            'subject' => 'required|string|max:160',
            'body_template' => 'required|string',
            'is_active' => 'required|boolean',
        ] : [];
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['template' => __('Check the notification template fields.')]);
        }

        return $rules;
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['*' => __('Check the notification template fields.')];
    }
}
