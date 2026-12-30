<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A line is always saved whole. The item and the line amount are set by the server. */
final class SupplierInvoiceItemRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The billed receipt line is chosen once; to bill another one, remove the line and add it.
            'goods_receipt_item_id' => $this->isMethod('post') ? ['bail', 'required', 'integer', 'min:1'] : ['missing'],
            'quantity' => ['bail', 'required', 'string', 'regex:/\A[0-9]{1,10}(\.[0-9]{1,4})?\z/', 'gt:0'],
            'unit_price' => ['bail', 'required', 'string', 'regex:/\A[0-9]{1,11}(\.[0-9]{1,4})?\z/'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'supplier_invoice_id' => ['missing'],
            'item_id' => ['missing'],
            'line_amount' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.regex' => __('Enter a quantity above zero, with up to four decimals.'),
            'quantity.gt' => __('Enter a quantity above zero, with up to four decimals.'),
            'unit_price.regex' => __('Enter a price of zero or more, with up to four decimals.'),
        ];
    }
}
