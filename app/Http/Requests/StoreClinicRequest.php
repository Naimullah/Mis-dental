<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Services\Clinics\ClinicService;
use Illuminate\Foundation\Http\FormRequest;

class StoreClinicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Clinic::class) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ClinicService::createRules();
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
