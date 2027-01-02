<?php

namespace App\Http\Requests\Ingredients;

use App\Policies\IngredientPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class IngredientRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(IngredientPolicy $policy): bool
    {
        return $policy->allows($this->user(), $this->action());
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => SafeText::normalize($this->input('name'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = in_array($this->action(), ['create', 'update'], true)
            ? ['name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()]] : [];
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['ingredient' => __('Check the ingredient fields.')]);
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.*' => __('Enter an ingredient name of up to 180 characters.')];
    }
}
