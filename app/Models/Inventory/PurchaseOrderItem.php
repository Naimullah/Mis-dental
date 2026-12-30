<?php

namespace App\Models\Inventory;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Factories\Inventory\PurchaseOrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $purchase_order_id
 * @property int $item_id
 * @property string $quantity
 * @property string $unit_cost_snapshot
 * @property string $expected_on
 */
final class PurchaseOrderItem extends Model
{
    /** @use HasFactory<PurchaseOrderItemFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['quantity', 'unit_cost_snapshot', 'expected_on'];

    protected static function newFactory(): PurchaseOrderItemFactory
    {
        return PurchaseOrderItemFactory::new();
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4'];
    }

    /** @param int<0,max> $minorUnits */
    public function total(int $minorUnits): BigDecimal
    {
        return BigDecimal::of($this->quantity)->multipliedBy($this->unit_cost_snapshot)
            ->toScale($minorUnits, RoundingMode::HalfUp);
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('purchase_order_id', $this->getRawOriginal('purchase_order_id'));
    }
}
