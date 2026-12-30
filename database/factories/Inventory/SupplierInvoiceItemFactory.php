<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\SupplierInvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupplierInvoiceItem> */
final class SupplierInvoiceItemFactory extends Factory
{
    protected $model = SupplierInvoiceItem::class;

    /**
     * Synthetic lines only. Pass clinic_id, a draft supplier_invoice_id, and the goods_receipt_item_id with its item_id.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['quantity' => '1', 'unit_price' => '100', 'line_amount' => '100'];
    }
}
