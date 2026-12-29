<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create takes the whole case; update takes only the fields being changed. */
final class LaboratoryCaseRequest extends FormRequest
{
    private const LONG_TEXT = ['material_specification', 'notes'];

    protected function prepareForValidation(): void
    {
        foreach (['case_no', 'work_type', 'shade_code', ...self::LONG_TEXT] as $field) {
            $value = $this->input($field);
            if (! is_string($value)) {
                continue;
            }
            $value = SafeText::normalize($value);
            if ($field === 'case_no') {
                $value = strtoupper($value);
            }
            $this->merge([$field => $value === '' ? null : $value]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $sometimes = $create ? [] : ['sometimes'];
        $id = ['bail', ...$sometimes, 'required', 'integer', 'min:1'];

        return [
            'patient_id' => $create ? $id : ['missing'],
            'case_no' => $create ? self::caseNo() : ['missing'],
            'dentist_id' => $id,
            'tooth_ids' => ['sometimes', 'array', 'max:52'],
            'tooth_ids.*' => ['bail', 'integer', 'min:1', 'distinct'],
            'laboratory_id' => $id,
            'plan_item_id' => [...$sometimes, 'nullable', 'integer', 'min:1'],
            'work_type' => ['bail', ...$sometimes, 'required', 'string', 'max:40', SafeText::rule()],
            // Line breaks are part of the instructions; other control and direction-override characters are refused.
            'material_specification' => ['bail', ...$sometimes, 'nullable', 'string', 'max:2000', self::multiline()],
            'shade_code' => ['bail', ...$sometimes, 'nullable', 'string', 'max:40', SafeText::rule()],
            'expected_back_at' => [...$sometimes, 'nullable', 'date_format:Y-m-d\TH:i'],
            'authored_locale_code' => [...$sometimes, 'nullable', 'string', Rule::exists('locales', 'code')->where('is_active', true)],
            'notes' => ['bail', ...$sometimes, 'nullable', 'string', 'max:2000', self::multiline()],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'status' => ['missing'],
            'sent_at' => ['missing'],
            'received_at' => ['missing'],
            'created_at' => ['missing'],
            'remake_of_case_id' => ['missing'],
        ];
    }

    /**
     * The optional history note of a cancellation or remake.
     *
     * @return list<mixed>
     */
    public static function historyNote(): array
    {
        return ['bail', 'nullable', 'string', 'max:500', self::multiline()];
    }

    /** @return list<mixed> */
    public static function caseNo(): array
    {
        return ['bail', 'required', 'string', 'regex:/\A[A-Z0-9._\/-]{1,40}\z/'];
    }

    public function messages(): array
    {
        return ['case_no.regex' => __('Use up to 40 letters, digits, hyphens, underscores, dots or slashes.')];
    }

    private static function multiline(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && ($problem = SafeText::problem(str_replace(["\r", "\n", "\t"], ' ', $value))) !== null) {
                $fail($problem);
            }
        };
    }
}
