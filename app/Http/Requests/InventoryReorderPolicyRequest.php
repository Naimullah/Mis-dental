<?php

namespace App\Http\Requests;

use App\Policies\InventoryReorderPolicyPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class InventoryReorderPolicyRequest extends FormRequest
{
    public function authorize(InventoryReorderPolicyPolicy $policy): bool
    {
        return $policy->abilities($this->user(), $this->route('clinic'), $this->route('branch'))[$this->isMethod('POST') ? 'create' : 'update'];
    }

    public function rules(): array
    {
        $parent = $this->isMethod('POST') ? ['required', 'integer', 'min:1'] : ['missing'];
        $quantity = ['bail', 'required', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'];

        return [
            'item_id' => $parent,
            'stock_location_id' => $parent,
            'minimum_quantity' => $quantity,
            'reorder_quantity' => [...$quantity, 'not_regex:/\A0+(?:\.0+)?\z/'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'id' => ['missing'],
            'is_active' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'minimum_quantity.regex' => __('Enter a nonnegative quantity with up to 14 whole digits and 4 decimal places.'),
            'reorder_quantity.regex' => __('Enter a positive quantity with up to 14 whole digits and 4 decimal places.'),
            'reorder_quantity.not_regex' => __('The reorder quantity must be greater than zero.'),
        ];
    }
}
