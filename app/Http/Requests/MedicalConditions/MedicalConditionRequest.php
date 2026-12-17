<?php

namespace App\Http\Requests\MedicalConditions;

use App\Models\MedicalConditions\MedicalCondition;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class MedicalConditionRequest extends FormRequest
{
    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.unique' => __('This code is already reserved.'),
            'code.regex' => __('Enter a valid permanent code.'),
            'code.required' => __('Enter a valid permanent code.'),
            'name.required' => __('Enter a valid English name.'),
        ];
    }

    public function authorize(): bool
    {
        return $this->user()?->can($this->isMethod('POST') ? 'create' : 'update', MedicalCondition::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::normalize($this->only(['code', 'name'])));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        if (is_string($input['code'] ?? null)) {
            $input['code'] = strtoupper(trim($input['code']));
        }
        if (is_string($input['name'] ?? null)) {
            $input['name'] = SafeText::normalize($input['name']);
        }

        return $input;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return self::constraints($this->isMethod('POST'));
    }

    /** @return array<string, list<mixed>> */
    public static function constraints(bool $create): array
    {
        return [
            'code' => $create
                ? ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z0-9_]+\z/', Rule::unique('medical_conditions', 'code')]
                : ['missing'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'is_active' => ['required', 'boolean'],
            'id' => ['missing'],
            'deleted_at' => ['missing'],
            'clinic_id' => ['missing'],
        ];
    }
}
