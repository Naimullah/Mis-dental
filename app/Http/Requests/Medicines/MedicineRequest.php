<?php

namespace App\Http\Requests\Medicines;

use App\Policies\MedicinePolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class MedicineRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(MedicinePolicy $policy): bool
    {
        return $policy->allows($this->user(), $this->action());
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
        if (is_string($this->input('generic_name'))) {
            $this->merge(['generic_name' => SafeText::normalize($this->input('generic_name'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [];
        if ($this->action() === 'create') {
            $rules['code'] = ['required', 'string', 'regex:/\A[A-Z0-9][A-Z0-9._-]{0,39}\z/'];
        }
        if (in_array($this->action(), ['create', 'update'], true)) {
            $rules['generic_name'] = ['bail', 'required', 'string', 'max:180', SafeText::rule(), 'regex:/[\p{L}\p{N}]/u'];
            $rules['is_active'] = ['required', 'boolean'];
        }
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['medicine' => __('Check the medicine fields.')]);
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.*' => __('Enter a medicine code of up to 40 characters.'),
            'generic_name.*' => __('Enter a generic name of up to 180 characters.'),
            'is_active.*' => __('Select an active or inactive status.'),
        ];
    }
}
