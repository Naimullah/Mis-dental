<?php

namespace App\Http\Requests;

use App\Models\Inventory\InventoryItem;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

/** Table 123. Permission, ownership, availability and SKU uniqueness are checked by the service. */
class InventoryItemRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $clean = [];
        if (is_string($this->input('sku'))) {
            $clean['sku'] = strtoupper(trim($this->input('sku')));
        }
        if (is_string($this->input('name'))) {
            $clean['name'] = SafeText::normalize($this->input('name'));
        }
        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // The SKU is chosen once; an update may not send it.
            'sku' => $this->isMethod('POST') ? ['required', 'string', 'regex:'.InventoryItem::SKU_PATTERN] : ['missing'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'category_id' => ['required', 'integer', 'min:1'],
            'base_unit_code' => ['required', 'string', 'max:40'],
            'lot_tracking' => ['required', 'boolean'],
            'expiry_tracking' => ['required', 'boolean'],
            'clinic_id' => ['missing'],
            'is_active' => ['missing'],
            'deleted_at' => ['missing'],
            'id' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['sku.regex' => __('Use up to 160 capital letters, digits, hyphens, underscores, dots or slashes.')];
    }
}
