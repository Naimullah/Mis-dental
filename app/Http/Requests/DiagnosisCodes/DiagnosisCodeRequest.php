<?php

namespace App\Http\Requests\DiagnosisCodes;

use App\Models\DiagnosisCodes\DiagnosisCode;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) takes the permanent code, the English name and the active flag. Update (PUT) takes the name and the
 * flag only: the code, id and archive state are never accepted. Authorization is done by the Gate policy here, by the
 * route and again in the catalog service, which also applies the clinical review rule.
 */
final class DiagnosisCodeRequest extends FormRequest
{
    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.unique' => __('This code is already reserved.'),
            'code.regex' => __('Enter a valid permanent code.'),
            'code.required' => __('Enter a valid permanent code.'),
            'code.max' => __('Enter a valid permanent code.'),
            'code.missing' => __('The code cannot be changed.'),
            'english_name.required' => __('Enter a valid English name.'),
            'is_active.*' => __('Choose whether the code is active.'),
        ];
    }

    public function authorize(): bool
    {
        return $this->user()?->can($this->isMethod('POST') ? 'create' : 'update', DiagnosisCode::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::normalize($this->only(['code', 'english_name'])));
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
        if (is_string($input['english_name'] ?? null)) {
            $input['english_name'] = SafeText::normalize($input['english_name']);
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
                ? ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z0-9_]+(\.[A-Z0-9_]+)*\z/', Rule::unique('diagnosis_codes', 'code')]
                : ['missing'],
            'english_name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'is_active' => ['required', 'boolean'],
            'id' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }
}
