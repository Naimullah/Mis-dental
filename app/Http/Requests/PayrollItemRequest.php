<?php

namespace App\Http\Requests;

use App\Enums\PayrollItemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The payroll comes from the route. A commission line takes its amount from the entry. */
final class PayrollItemRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('post');
        $commission = $this->input('item_type') === PayrollItemType::Commission->value;
        $rules = [
            'item_type' => ['required', Rule::enum(PayrollItemType::class)],
            'description' => ['nullable', 'string', 'max:500'],
            'amount' => $commission ? ['missing'] : ['required', 'regex:/\A[0-9]{1,15}(\.[0-9]{1,4})?\z/'],
            'commission_entry_id' => $create && $commission ? ['required', 'integer', 'min:1'] : ['missing'],
        ];
        foreach (['id', 'clinic_id', 'payroll_id'] as $field) {
            $rules[$field] = ['missing'];
        }

        return $rules;
    }
}
