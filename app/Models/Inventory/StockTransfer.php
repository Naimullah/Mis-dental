<?php

namespace App\Models\Inventory;

use App\Enums\StockTransferStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\StockTransferFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Table 160. Written through StockTransfers; archived, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property string $transfer_no
 * @property int $from_location_id
 * @property int $to_location_id
 * @property StockTransferStatus $status
 * @property int $requested_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $shipped_at
 * @property CarbonImmutable|null $received_at
 */
final class StockTransfer extends Model
{
    /** @use HasFactory<StockTransferFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['from_location_id', 'to_location_id'];

    protected $attributes = ['status' => 'requested'];

    protected static function newFactory(): StockTransferFactory
    {
        return StockTransferFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => StockTransferStatus::class, 'from_location_id' => 'integer', 'to_location_id' => 'integer',
            'shipped_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime'];
    }

    // Keep the clinic predicate on Eloquent updates, including soft deletion and restore.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'));
    }
}
