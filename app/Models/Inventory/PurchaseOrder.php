<?php

namespace App\Models\Inventory;

use App\Enums\PurchaseOrderStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int|null $supplier_id
 * @property string $po_no
 * @property CarbonImmutable $ordered_at
 * @property string $currency_code
 * @property PurchaseOrderStatus $status
 * @property int|null $approved_by
 * @property int|null $approved_by
 */
final class PurchaseOrder extends Model
{
    /** @use HasFactory<PurchaseOrderFactory> */
    use HasFactory, SoftDeletes;

    public const UPDATED_AT = null;

    protected $fillable = ['supplier_id', 'currency_code', 'ordered_at'];

    protected $attributes = ['status' => 'draft'];

    protected static function newFactory(): PurchaseOrderFactory
    {
        return PurchaseOrderFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => PurchaseOrderStatus::class, 'ordered_at' => 'immutable_datetime'];
    }

    /** @return HasMany<PurchaseOrderItem, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->where('purchase_order_items.clinic_id', $this->clinic_id);
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('branch_id', $this->getRawOriginal('branch_id'));
    }
}
