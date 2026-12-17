<?php

namespace App\Http\Requests\MedicalConditions;

use App\Models\MedicalConditions\MedicalConditionTranslation;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class MedicalConditionTranslationRequest extends FormRequest
{
    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'display_name.required' => __('Enter a display name.'),
            'display_name.max' => __('The display name is too long.'),
        ];
    }

    /** The service then requires create or update depending on whether the row exists. */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->can('create', MedicalConditionTranslation::class)
            || $user->can('update', MedicalConditionTranslation::class));
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::normalize($this->only(['display_name', 'description'])));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        if (is_string($input['display_name'] ?? null)) {
            $input['display_name'] = SafeText::normalize($input['display_name']);
        }
        if (is_string($input['description'] ?? null)) {
            $input['description'] = SafeText::normalize($input['description']);
            if ($input['description'] === '') {
                $input['description'] = null;
            }
        }

        return $input;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return self::constraints();
    }

    /** @return array<string, list<mixed>> */
    public static function constraints(): array
    {
        return [
            'display_name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'description' => ['nullable', 'string', 'max:5000', SafeText::rule()],
            'condition_id' => ['missing'],
            'locale_code' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }
}
