<?php

namespace App\Http\Requests;

use App\Concerns\SpecialtyValidationRules;
use App\Policies\SpecialtyPolicy;
use Illuminate\Foundation\Http\FormRequest;

class SpecialtyRequest extends FormRequest
{
    use SpecialtyValidationRules;

    public function authorize(): bool
    {
        return $this->user() !== null && app(SpecialtyPolicy::class)->allows($this->user(), $this->isMethod('POST') ? 'create' : 'update');
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeSpecialtyInput($this->only(['code', 'name'])));
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...$this->specialtyRules($this->isMethod('POST')), 'is_active' => ['missing'], 'id' => ['missing']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.regex' => __('Use 2 to 40 capital letters, digits or underscores, starting with a letter.')];
    }
}
