<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\InventoryReorderPolicyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $item_id
 * @property int $stock_location_id
 * @property string $minimum_quantity
 * @property string $reorder_quantity
 * @property bool $is_active
 */
final class InventoryReorderPolicy extends Model
{
    /** @use HasFactory<InventoryReorderPolicyFactory> */
    use HasFactory, SoftDeletes;

    public const QUANTITIES = ['minimum_quantity', 'reorder_quantity'];

    public $timestamps = false;

    protected $fillable = self::QUANTITIES;

    protected $attributes = ['is_active' => true];

    protected static function newFactory(): InventoryReorderPolicyFactory
    {
        return InventoryReorderPolicyFactory::new();
    }

    protected function casts(): array
    {
        return ['minimum_quantity' => 'decimal:4', 'reorder_quantity' => 'decimal:4', 'is_active' => 'boolean'];
    }

    protected function setKeysForSaveQuery($query)
    {
        return parent::setKeysForSaveQuery($query)
            ->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('stock_location_id', $this->getRawOriginal('stock_location_id'));
    }
}
