<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A new line bills a procedure (procedure, discount, tax code) or is typed (description, quantity, price, discount, tax
 * code). An edit takes the same fields except the procedure; removal takes nothing. Tax amount, line total, invoice and
 * clinic are never accepted. Authorization is done by the route's branch permission middleware and again in the service.
 */
final class InvoiceItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();
        $teeth = ['array', 'max:52'];
        $tooth = ['bail', 'integer', 'min:1', 'distinct'];
        if (str_ends_with($route, 'invoice_item_teeth.update')) {
            return ['tooth_ids' => ['present', ...$teeth], 'tooth_ids.*' => $tooth];
        }
        $create = str_ends_with($route, '.store');
        if (! $create && ! str_ends_with($route, '.update')) {
            return [];
        }
        $typed = $create && $this->input('procedure_id') !== null ? ['prohibited'] : [$create ? 'required' : 'sometimes'];
        // Plain decimals only: no sign, exponent or thousands separator.
        $money = 'regex:/\A[0-9]{1,11}(\.[0-9]{1,4})?\z/';
        $rules = [
            'description_snapshot' => ['bail', ...$typed, 'string', 'max:255', 'regex:/\A[^\x00]*[^\x00\s\x{00A0}][^\x00]*\z/u'],
            'quantity' => ['bail', ...$typed, 'regex:/\A[0-9]{1,8}(\.[0-9]{1,4})?\z/', 'gt:0'],
            'unit_price_snapshot' => ['bail', ...$typed, $money],
            'line_discount_snapshot' => ['bail', 'nullable', $money],
            'tax_code_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'tooth_ids' => ['sometimes', ...$teeth],
            'tooth_ids.*' => $tooth,
        ];

        return $create ? ['procedure_id' => ['bail', 'nullable', 'integer', 'min:1']] + $rules : $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'procedure_id.*' => __('This procedure cannot be billed on this invoice.'),
            'description_snapshot.prohibited' => __('A billed procedure keeps its description, quantity and price.'),
            'quantity.prohibited' => __('A billed procedure keeps its description, quantity and price.'),
            'unit_price_snapshot.prohibited' => __('A billed procedure keeps its description, quantity and price.'),
            'description_snapshot.*' => __('Enter a description of at most 255 characters.'),
            'quantity.*' => __('Enter a quantity above zero, with at most 4 decimals.'),
            'unit_price_snapshot.*' => __('Enter a valid price.'),
            'line_discount_snapshot.*' => __('Enter a valid discount.'),
            'tax_code_id.*' => __('Select a tax code that applies today.'),
            'tooth_ids.*' => __('Choose teeth from the tooth list.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->query() !== [] || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected invoice line fields were submitted.'));
                }
            },
        ];
    }
}
