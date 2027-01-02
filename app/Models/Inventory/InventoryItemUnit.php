<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\InventoryItemUnitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Table 124. Written only through InventoryItemUnits; archived, never deleted.
 * base_units_per_unit: how many of the item's base unit make one of this unit (a box of 100 pieces is 100).
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $item_id
 * @property string $unit_code
 * @property string $base_units_per_unit
 * @property string|null $barcode
 * @property Carbon|null $deleted_at
 */
class InventoryItemUnit extends Model
{
    /** @use HasFactory<InventoryItemUnitFactory> */
    use HasFactory, SoftDeletes;

    /** What an edit may change; the clinic, item and unit never do. */
    public const EDITABLE = ['base_units_per_unit', 'barcode'];

    public $timestamps = false;

    protected $fillable = ['item_id', 'unit_code', ...self::EDITABLE];

    protected static function newFactory(): InventoryItemUnitFactory
    {
        return InventoryItemUnitFactory::new();
    }

    /** Convert a count of this pack to the item's base unit without rounding the product. */
    public function baseQuantity(string $count): \Brick\Math\BigDecimal
    {
        return \Brick\Math\BigDecimal::of($this->base_units_per_unit)->multipliedBy($count)->strippedOfTrailingZeros();
    }

    protected function casts(): array
    {
        return ['item_id' => 'integer', 'base_units_per_unit' => 'decimal:4'];
    }
}
