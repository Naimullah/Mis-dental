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
        $rows = $this->input('translations');
        if (is_array($rows)) {
            foreach ($rows as $i => $row) {
                foreach (['display_name', 'description'] as $field) {
                    if (is_array($row) && is_string($row[$field] ?? null)) {
                        $text = SafeText::normalize($row[$field]);
                        $rows[$i][$field] = $text === '' ? null : $text;
                    }
                }
            }
            $clean['translations'] = $rows;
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
            'translations' => ['sometimes', 'array', 'list'],
            'translations.*' => ['array:locale_code,display_name,description,state'],
            'translations.*.locale_code' => ['required', 'string', 'max:20', 'distinct:strict'],
            'translations.*.state' => ['sometimes', 'in:new,active,archived'],
            'translations.*.display_name' => ['bail', 'present', 'required_with:translations.*.description', 'nullable', 'string', 'max:200', SafeText::rule()],
            'translations.*.description' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace(["\r", "\n"], '', $value))) !== null) {
                    $fail($problem);
                }
            }],
            'item_id' => ['missing'],
            'clinic_id' => ['missing'],
            'is_active' => ['missing'],
            'deleted_at' => ['missing'],
            'id' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'translations.*.display_name.required_with' => __('Enter a translated name for this description.'),
            'translations.*.locale_code.distinct' => __('Each language can appear only once.'),
            'sku.regex' => __('Use up to 160 capital letters, digits, hyphens, underscores, dots or slashes.'),
        ];
    }
}
