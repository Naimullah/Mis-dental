<?php

namespace App\Http\Requests;

use App\Services\Clinics\ClinicService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateClinicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('clinic')) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ClinicService::updateRules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ClinicService::messages();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(ClinicService::normalize($this->only(['code', 'name', 'short_name'])));
    }
}
