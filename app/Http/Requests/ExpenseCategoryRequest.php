<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Models\Finance\ExpenseCategory;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/** Table 115. Permission and uniqueness are checked by the service. */
class ExpenseCategoryRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $clean = [];
        if (is_string($this->input('name'))) {
            $clean['name'] = SafeText::normalize($this->input('name'));
        }
        if (is_string($this->input('code'))) {
            $clean['code'] = strtoupper(trim($this->input('code')));
        }
        if (is_array($this->input('translations'))) {
            $clean['translations'] = array_map(fn (mixed $value): mixed => is_string($value) ? SafeText::normalize($value) : $value, $this->input('translations'));
        }
        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // On an edit the code may be repeated, but the service refuses a different one.
            'code' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'regex:'.ExpenseCategory::CODE_PATTERN],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            // Table 120. The service accepts only languages enabled for the clinic.
            'translations' => ['sometimes', 'array:'.implode(',', $this->languages())],
            'translations.*' => ['bail', 'nullable', 'string', 'max:160', SafeText::rule()],
            'clinic_id' => ['missing'],
            'is_active' => ['missing'],
            'id' => ['missing'],
        ];
    }

    /** @return list<string> */
    private function languages(): array
    {
        $clinic = $this->route('clinic');

        return array_values(DB::table('clinic_supported_locales')->where('clinic_id', $clinic instanceof Clinic ? $clinic->id : 0)
            ->where('is_enabled', true)->pluck('locale_code')->map(fn ($code): string => (string) $code)->all());
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.regex' => __('Use 2 to 40 capital letters, digits or underscores, starting with a letter.'),
            'translations.array' => __('Choose a language enabled for this clinic.'),
        ];
    }
}
