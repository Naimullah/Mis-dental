<?php

namespace App\Http\Requests;

use App\Enums\MeasurementDimension;
use App\Models\Inventory\MeasurementUnit;
use App\Policies\MeasurementUnitPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Table 122. Code uniqueness is checked by the service. */
class MeasurementUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && app(MeasurementUnitPolicy::class)->allows($this->user(), $this->isMethod('POST') ? 'create' : 'update');
    }

    protected function prepareForValidation(): void
    {
        $clean = [];
        if (is_string($this->input('code'))) {
            $clean['code'] = strtolower(trim($this->input('code')));
        }
        if (is_string($this->input('name'))) {
            $clean['name'] = SafeText::normalize($this->input('name'));
        }
        if (is_array($this->input('translations'))) {
            $clean['translations'] = array_map(fn (mixed $values): mixed => is_array($values)
                ? array_map(fn (mixed $value): mixed => is_string($value) ? SafeText::normalize($value) : $value, $values)
                : $values, $this->input('translations'));
        }
        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // The code is chosen once; an update may not send it.
            'code' => $this->isMethod('POST') ? ['required', 'string', 'regex:'.MeasurementUnit::CODE_PATTERN] : ['missing'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'dimension' => ['required', Rule::enum(MeasurementDimension::class)],
            'precision' => ['required', 'integer', 'between:0,'.MeasurementUnit::MAX_PRECISION],
            'deleted_at' => ['missing'],
            // Table 129. Any active language; a language needs both values or neither.
            'translations' => ['sometimes', 'array:'.implode(',', DB::table('locales')->where('is_active', true)->pluck('code')->all())],
            'translations.*' => ['array:display_name,short_label'],
            'translations.*.display_name' => ['bail', 'nullable', 'required_with:translations.*.short_label', 'string', 'max:120', SafeText::rule()],
            'translations.*.short_label' => ['bail', 'nullable', 'required_with:translations.*.display_name', 'string', 'max:30', SafeText::rule()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $both = __('Enter both the name and the short label, or leave both empty.');

        return [
            'code.regex' => __('Use up to 40 lowercase letters, digits or underscores, starting with a letter.'),
            'translations.array' => __('Choose an active language.'),
            'translations.*.display_name.required_with' => $both,
            'translations.*.short_label.required_with' => $both,
        ];
    }
}
