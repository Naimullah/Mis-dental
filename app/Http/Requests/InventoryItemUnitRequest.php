<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** Table 124. Permission, ownership, availability and the rules between rows are checked by the service. */
class InventoryItemUnitRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $barcode = $this->input('barcode');
        if (is_string($barcode)) {
            // Surrounding space from a scanner or paste is dropped; leading zeros stay.
            $this->merge(['barcode' => Str::trim($barcode) ?: null]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        // The item and unit are chosen once; an update may not send them.
        $once = fn (array $rules): array => $this->isMethod('POST') ? $rules : ['missing'];

        return [
            'item_id' => $once(['required', 'integer', 'min:1']),
            'unit_code' => $once(['required', 'string', 'max:40']),
            'base_units_per_unit' => ['bail', 'required', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,4})?\z/', 'not_regex:/\A0+(?:\.0+)?\z/'],
            'barcode' => ['bail', 'present', 'nullable', 'string', 'max:160', 'regex:/\A\S+\z/u', SafeText::rule()],
            'clinic_id' => ['missing'],
            'deleted_at' => ['missing'],
            'id' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $quantity = __('Enter a quantity greater than zero, with up to 10 whole digits and 4 decimal places.');

        return [
            'base_units_per_unit.regex' => $quantity,
            'base_units_per_unit.not_regex' => $quantity,
            'barcode.regex' => __('A barcode cannot contain spaces.'),
        ];
    }
}
