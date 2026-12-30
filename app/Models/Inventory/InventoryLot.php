<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\InventoryLotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $item_id
 * @property string $lot_code
 * @property string|null $expiry_date
 * @property string|null $received_on
 * @property string|null $manufacturer
 * @property Carbon|null $deleted_at
 */
final class InventoryLot extends Model
{
    /** @use HasFactory<InventoryLotFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    public const EDITABLE = ['expiry_date', 'received_on', 'manufacturer'];

    protected $fillable = self::EDITABLE;

    public function expiredOn(string $localDate): bool
    {
        return $this->expiry_date !== null && $this->expiry_date < $localDate;
    }
}
