<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Policies\AnnouncementPostPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class AnnouncementPostRequest extends FormRequest
{
    public function authorize(AnnouncementPostPolicy $policy): bool
    {
        $clinic = $this->route('clinic');
        if (! $clinic instanceof Clinic || ! $this->user()) {
            return false;
        }
        $policy->authorize($this->user(), $clinic, $this->routeIs('*.store') ? 'create' : 'update');

        return true;
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        $rules = match (true) {
            $this->routeIs('*.publish') => ['published_at' => 'nullable|date'],
            $this->routeIs('*.archive') => [],
            default => ['title' => 'required|string', 'body' => 'required|string',
                'expires_at' => 'nullable|date', 'branch_id' => 'present|nullable|integer|min:1'],
        };
        $unexpected = array_diff_key($this->except('_token', '_method'), $rules);
        if ($unexpected) {
            throw ValidationException::withMessages([array_key_first($unexpected) => __('Check the announcement fields.')]);
        }

        return $rules;
    }
}
