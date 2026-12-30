<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\SupplierInvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 166: a line of a supplier bill. Written through SupplierInvoiceItems; only a draft bill's lines change.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $supplier_invoice_id
 * @property int $goods_receipt_item_id
 * @property int $item_id
 * @property string $quantity
 * @property string $unit_price
 * @property string $line_amount
 */
final class SupplierInvoiceItem extends Model
{
    /** @use HasFactory<SupplierInvoiceItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['quantity', 'unit_price'];

    protected static function newFactory(): SupplierInvoiceItemFactory
    {
        return SupplierInvoiceItemFactory::new();
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'line_amount' => 'decimal:4', 'clinic_id' => 'integer',
            'supplier_invoice_id' => 'integer', 'goods_receipt_item_id' => 'integer', 'item_id' => 'integer'];
    }

    // Keep the clinic predicate on Eloquent updates and deletes.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
