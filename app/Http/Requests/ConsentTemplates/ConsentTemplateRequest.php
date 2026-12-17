<?php

namespace App\Http\Requests\ConsentTemplates;

use App\Models\ConsentTemplates\ConsentTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ConsentTemplateRequest extends FormRequest
{
    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'consent_code.unique' => __('This code is already reserved.'),
            'consent_code.*' => __('Enter a valid template code.'),
            'consent_type.*' => __('Enter a valid consent type.'),
            'is_active.*' => __('Select a valid template status.'),
        ];
    }

    public function authorize(): bool
    {
        return $this->user()?->can($this->isMethod('POST') ? 'create' : 'update',
            [ConsentTemplate::class, (int) $this->route('clinic')]) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::normalize($this->only(['consent_code', 'consent_type'])));
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        foreach (['consent_code', 'consent_type'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = strtoupper(trim($data[$field]));
            }
        }

        return $data;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return self::constraints((int) $this->route('clinic'), $this->isMethod('POST'));
    }

    /** @return array<string, list<mixed>> */
    public static function constraints(int $clinicId, bool $create): array
    {
        $identifier = ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z0-9_]+\z/'];

        return [
            'consent_code' => $create
                ? [...$identifier, Rule::unique('consent_templates', 'consent_code')->where('clinic_id', $clinicId)]
                : ['missing'],
            'consent_type' => $identifier,
            'is_active' => ['required', 'boolean'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }
}
