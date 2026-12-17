<?php

namespace App\Http\Requests;

use App\Models\Employees\Employee;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** T05.03. The employee number is set once, when hiring. */
class SaveEmployeeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['employee_no', 'first_name', 'last_name'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => SafeText::normalize($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        $hiring = $this->isMethod('post');
        $name = ['bail', 'required', 'string', 'max:100', SafeText::rule()];

        return [
            'employee_no' => $hiring ? ['bail', 'required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/'] : ['missing'],
            'user_id' => ['nullable', 'integer'],
            'department_id' => ['required', 'integer'],
            'position_id' => ['required', 'integer'],
            'first_name' => $name,
            'last_name' => $name,
            'hire_date' => ['required', 'date_format:Y-m-d'],
            'employment_type' => ['required', Rule::in(Employee::TYPES)],
            // A new employee cannot start out terminated.
            'status' => ['required', Rule::in($hiring ? ['active', 'on_leave', 'suspended'] : Employee::STATUSES)],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
        ];
    }

    public function attributes(): array
    {
        return ['employee_no' => mb_strtolower(__('Employee number')), 'user_id' => mb_strtolower(__('Linked user account')), 'department_id' => mb_strtolower(__('Department')), 'position_id' => mb_strtolower(__('Position')), 'first_name' => mb_strtolower(__('First name')), 'last_name' => mb_strtolower(__('Last name')), 'hire_date' => mb_strtolower(__('Hire date')), 'employment_type' => mb_strtolower(__('Employment type')), 'status' => mb_strtolower(__('Status'))];
    }
}
