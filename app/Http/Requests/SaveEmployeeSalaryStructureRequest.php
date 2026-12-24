<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Policies\EmployeeSalaryStructurePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class SaveEmployeeSalaryStructureRequest extends FormRequest
{
    public function operation(): string
    {
        return Str::afterLast($this->route()->getName(), '.');
    }

    public function authorize(EmployeeSalaryStructurePolicy $policy): bool
    {
        $clinic = $this->route('clinic');

        return $clinic instanceof Clinic && ($policy->abilities($this->user(), $clinic)[$this->operation()] ?? false);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $create = $this->operation() === 'create';
        $edit = $create || $this->operation() === 'update';
        $amount = $edit ? ['required', 'regex:/\A[0-9]{1,15}(?:\.[0-9]{1,12})?\z/'] : ['missing'];

        return [
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'approved_by' => ['missing'],
            'deleted_at' => ['missing'],
            'revision' => $create ? ['missing'] : ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'employee_id' => $create ? ['required', 'integer', 'min:1'] : ['missing'],
            'base_salary' => $amount,
            'fixed_allowance' => $amount,
            'currency_code' => $edit ? ['required', 'string', 'regex:/\A[A-Z]{3}\z/'] : ['missing'],
            'effective_from' => $edit ? ['required', 'date_format:Y-m-d'] : ['missing'],
            'effective_to' => $edit ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'] : ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $money = __('Enter a nonnegative amount up to 15 whole digits and 12 decimal places.');

        return [
            'base_salary.regex' => $money,
            'fixed_allowance.regex' => $money,
            'effective_to.after_or_equal' => __('The end date must be on or after the start date.'),
            'required' => __('This field is required.'),
            'date_format' => __('Enter a valid date.'),
            'missing' => __('This field cannot be changed.'),
            'revision.regex' => __('This salary record changed. Reload the page.'),
        ];
    }
}
