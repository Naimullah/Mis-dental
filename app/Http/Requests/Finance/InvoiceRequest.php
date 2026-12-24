<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create takes the patient, currency (the branch's when left out), due date and notes; update takes the due date and
 * notes, both replaced; issue takes nothing; void takes the reason. Clinic, branch, legal entity, number, state and
 * totals are never accepted. Authorization is done by the route's branch permission middleware and again in the service.
 */
final class InvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency_code'))) {
            $this->merge(['currency_code' => strtoupper(trim($this->input('currency_code')))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();
        // The text rules mirror the table: no NUL, not blank.
        $text = 'regex:/\A[^\x00]*[^\x00\s\x{00A0}][^\x00]*\z/u';
        $draft = [
            'due_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'notes' => ['bail', 'nullable', 'string', 'max:8000', $text],
        ];
        if (str_ends_with($route, '.store')) {
            return [
                'patient_id' => ['bail', 'required', 'integer', 'min:1'],
                'currency_code' => ['bail', 'nullable', 'string', 'size:3'],
            ] + $draft;
        }
        if (str_ends_with($route, '.update')) {
            return $draft;
        }
        if (str_ends_with($route, '.void')) {
            return ['reason' => ['bail', 'required', 'string', 'max:500', $text]];
        }

        return [];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'patient_id.*' => __('Select a patient of this branch.'),
            'currency_code.*' => __('Select an active currency.'),
            'due_date.*' => __('Enter a valid due date.'),
            'notes.*' => __('Enter notes of at most 8000 characters.'),
            'reason.*' => __('Enter the reason (at most 500 characters).'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->query() !== [] || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected invoice fields were submitted.'));
                }
            },
        ];
    }
}
