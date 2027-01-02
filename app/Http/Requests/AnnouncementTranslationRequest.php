<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Policies\AnnouncementTranslationPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class AnnouncementTranslationRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(AnnouncementTranslationPolicy $policy): bool
    {
        $clinic = $this->route('clinic');
        if (! $clinic instanceof Clinic || ! $this->user()) {
            return false;
        }
        $policy->post($this->user(), $clinic, (int) $this->route('announcement'), $this->action());

        return true;
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        $rules = in_array($this->action(), ['create', 'update'], true)
            ? ['title' => 'required|string', 'body' => 'required|string'] : [];
        if (array_diff_key($this->except('_token', '_method'), $rules)) {
            throw ValidationException::withMessages(['locale_code' => __('Check the translation fields.')]);
        }

        return $rules;
    }
}
