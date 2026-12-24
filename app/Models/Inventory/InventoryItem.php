<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\InventoryItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Table 123. Written only through InventoryItems; archived, never deleted. No stock balance is stored here.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $category_id
 * @property string $sku
 * @property string $name
 * @property string $base_unit_code
 * @property bool $lot_tracking
 * @property bool $expiry_tracking
 * @property bool $is_active
 * @property Carbon|null $deleted_at
 */
class InventoryItem extends Model
{
    /** @use HasFactory<InventoryItemFactory> */
    use HasFactory, SoftDeletes;

    public const SKU_PATTERN = '/\A[A-Z0-9_.\/\-]{1,160}\z/';

    /** What an edit may change; the SKU and the clinic never do. */
    public const EDITABLE = ['category_id', 'name', 'base_unit_code', 'lot_tracking', 'expiry_tracking'];

    public $timestamps = false;

    protected $fillable = ['sku', ...self::EDITABLE];

    protected $attributes = ['is_active' => true];

    protected static function newFactory(): InventoryItemFactory
    {
        return InventoryItemFactory::new();
    }

    protected function casts(): array
    {
        return ['category_id' => 'integer', 'lot_tracking' => 'boolean', 'expiry_tracking' => 'boolean', 'is_active' => 'boolean'];
    }
}
