<?php

namespace App\Models\Inventory;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Factories\Inventory\StockTransactionLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $transaction_id
 * @property int $item_id
 * @property int|null $lot_id
 * @property int $stock_location_id
 * @property string $quantity_delta_base
 * @property string $unit_cost_snapshot
 */
final class StockTransactionLine extends Model
{
    /** @use HasFactory<StockTransactionLineFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['item_id', 'lot_id', 'stock_location_id', 'quantity_delta_base', 'unit_cost_snapshot'];

    protected static function newFactory(): StockTransactionLineFactory
    {
        return StockTransactionLineFactory::new();
    }

    protected function casts(): array
    {
        return [
            'item_id' => 'integer', 'stock_location_id' => 'integer', 'lot_id' => 'integer',
            'quantity_delta_base' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4',

        ];
    }

    /** @param int<0,max> $places */
    public function total(int $places): string
    {
        return (string) BigDecimal::of($this->quantity_delta_base)->multipliedBy($this->unit_cost_snapshot)
            ->toScale($places, RoundingMode::HalfUp);
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))->where('transaction_id', $this->getRawOriginal('transaction_id'));
    }
}
