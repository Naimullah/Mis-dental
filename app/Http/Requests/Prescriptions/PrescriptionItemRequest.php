<?php

namespace App\Http\Requests\Prescriptions;

use App\Models\Branches\ClinicBranch;
use App\Policies\PrescriptionItemPolicy;
use App\Services\Prescriptions\ValidatesPrescriptionItems;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class PrescriptionItemRequest extends FormRequest
{
    use ValidatesPrescriptionItems;

    public function authorize(PrescriptionItemPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && $policy->grants($this->user(), $branch)[$this->isMethod('POST') ? 'create' : 'update'];
    }

    protected function prepareForValidation(): void
    {
        if ($this->query->count() || array_diff_key($this->except('_token'), $this->rules())) {
            throw ValidationException::withMessages(['item' => __('Check the prescription item fields.')]);
        }
        if (is_string($this->input('quantity'))) {
            $this->merge(['quantity' => $this->decimalDigits($this->input('quantity'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['medicine_id' => ['nullable', 'integer', 'min:1'], 'version' => ['required', 'string', 'size:64']] + $this->itemRules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'frequency.regex' => __('Enter a frequency with words or a time unit.'),
            'frequency.not_regex' => __('Enter a frequency with words or a time unit.'),
            'quantity_unit.regex' => __('Enter the dispensing unit without a number.'),
            'route.regex' => __('Enter an administration route.'),
            'medicine_name_snapshot.regex' => __('Enter a medicine name.'),
        ];
    }
}
