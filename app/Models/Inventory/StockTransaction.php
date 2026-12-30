<?php

namespace App\Models\Inventory;

use App\Enums\StockTransactionType;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\StockTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property string $transaction_no
 * @property StockTransactionType $transaction_type
 * @property int|null $goods_receipt_id
 * @property int|null $transfer_id
 * @property int|null $treatment_usage_id
 * @property CarbonImmutable|null $posted_at
 * @property int|null $posted_by
 * @property int|null $reversal_of_id
 */
final class StockTransaction extends Model
{
    /** @use HasFactory<StockTransactionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['transaction_no'];

    protected $attributes = ['transaction_type' => 'adjustment'];

    protected static function newFactory(): StockTransactionFactory
    {
        return StockTransactionFactory::new();
    }

    protected function casts(): array
    {
        return ['transaction_type' => StockTransactionType::class, 'posted_at' => 'immutable_datetime'];
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('branch_id', $this->getRawOriginal('branch_id'));
    }
}
