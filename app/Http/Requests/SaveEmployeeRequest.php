<?php

namespace App\Http\Requests;

use App\Models\Employee;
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
}
