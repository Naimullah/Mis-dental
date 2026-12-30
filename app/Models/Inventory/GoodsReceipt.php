<?php

namespace App\Models\Inventory;

use App\Enums\GoodsReceiptStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\GoodsReceiptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $purchase_order_id
 * @property int|null $supplier_id
 * @property string $receipt_no
 * @property CarbonImmutable|null $received_at
 * @property GoodsReceiptStatus $status
 * @property int|null $received_by
 */
final class GoodsReceipt extends Model
{
    /** @use HasFactory<GoodsReceiptFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['receipt_no'];

    protected $attributes = ['status' => 'draft'];

    protected static function newFactory(): GoodsReceiptFactory
    {
        return GoodsReceiptFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => GoodsReceiptStatus::class, 'received_at' => 'immutable_datetime'];
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('branch_id', $this->getRawOriginal('branch_id'));
    }
}
