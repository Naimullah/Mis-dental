<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Policies\ExpensePolicy;
use Illuminate\Foundation\Http\FormRequest;

final class ExpenseRequest extends FormRequest
{
    public function authorize(ExpensePolicy $policy): bool
    {
        $action = $this->route()->getActionMethod();
        $permission = $policy->permission($action === 'store' ? 'create' : $action);

        $clinic = $this->route('clinic');

        return $clinic instanceof Clinic && ($policy->access($this->user(), $clinic)[$permission] ?? []) !== [];
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        $fields = [
            'branch_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', 'integer', 'min:1'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'account_id' => ['nullable', 'integer', 'min:1'],
            'expense_no' => ['required', 'string', 'max:40'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'title' => ['required', 'string', 'max:180'],
            'amount' => ['required', 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/'],
            'currency_code' => ['required', 'string', 'size:3'],
            'description' => ['nullable', 'string'],
        ];
        if (! $this->routeIs('clinic.expenses.store', 'clinic.expenses.update')) {
            $fields = array_fill_keys(array_keys($fields), ['missing']);
        }
        $fields['reason'] = $this->routeIs('clinic.expenses.reject', 'clinic.expenses.void') ? ['required', 'string', 'max:500'] : ['missing'];

        return $fields + array_fill_keys(['id', 'clinic_id', 'status', 'created_by', 'approved_by', 'journal_entry_id', 'created_at', 'deleted_at'], ['missing']);
    }
}
