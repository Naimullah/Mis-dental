<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\GoodsReceiptItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $goods_receipt_id
 * @property int $purchase_order_item_id
 * @property int $item_id
 * @property int|null $lot_id
 * @property int $stock_location_id
 * @property string $quantity_base
 * @property string $unit_cost_snapshot
 */
final class GoodsReceiptItem extends Model
{
    /** @use HasFactory<GoodsReceiptItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['lot_id', 'stock_location_id', 'quantity_base'];

    protected static function newFactory(): GoodsReceiptItemFactory
    {
        return GoodsReceiptItemFactory::new();
    }

    protected function casts(): array
    {
        return ['lot_id' => 'integer', 'stock_location_id' => 'integer',
            'quantity_base' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4'];
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'));
    }
}
