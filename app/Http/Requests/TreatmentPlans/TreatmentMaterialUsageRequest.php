<?php

namespace App\Http\Requests\TreatmentPlans;

use Illuminate\Foundation\Http\FormRequest;

final class TreatmentMaterialUsageRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        $fixed = array_fill_keys(['id', 'clinic_id', 'branch_id', 'patient_id', 'session_id', 'status', 'posted_at',
            'deleted_at', 'stock_transaction_id', 'currency_code', 'base_unit_code'], ['missing']);
        if (! $this->routeIs('clinic.treatment_material_usages.store', 'clinic.treatment_material_usages.update')) {
            return $fixed + array_fill_keys(['procedure_id', 'item_id', 'lot_id', 'stock_location_id', 'quantity_base', 'unit_cost_snapshot', 'expected_currency'], ['missing']);
        }

        return $fixed + [
            'expected_currency' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'procedure_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['required', 'integer', 'min:1'],
            'lot_id' => ['nullable', 'integer', 'min:1'],
            'stock_location_id' => ['required', 'integer', 'min:1'],
            'quantity_base' => ['bail', 'required', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A0+(?:\.0+)?\z/'],
            'unit_cost_snapshot' => ['required', 'regex:/\A[0-9]{1,15}(?:\.[0-9]{1,4})?\z/'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'expected_currency.*' => __('Check the branch currency and re-enter the unit cost.'),
            'procedure_id.*' => __('Choose a performed or signed procedure from this session.'),
            'item_id.*' => __('Choose an active item in this clinic.'),
            'lot_id.*' => __('Choose an available lot for this item and location.'),
            'stock_location_id.*' => __('Choose an active stock location in the session branch.'),
            'quantity_base.*' => __('Enter a positive quantity with up to 14 whole digits and 4 decimal places.'),
            'unit_cost_snapshot.*' => __('Enter a nonnegative unit cost with up to 15 whole digits and 4 decimal places.'),
        ];
    }
}
