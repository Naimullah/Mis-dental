<?php

namespace App\Models\Inventory;

use Carbon\CarbonImmutable;
use Database\Factories\Inventory\StockBalanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Read by the full clinic, location, item and optional lot key.
 *
 * @property int $clinic_id
 * @property int $stock_location_id
 * @property int $item_id
 * @property int|null $lot_id
 * @property string $quantity_base
 * @property CarbonImmutable $updated_at
 */
final class StockBalance extends Model
{
    /** @use HasFactory<StockBalanceFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['quantity_base' => 'decimal:4', 'updated_at' => 'immutable_datetime'];

    protected static function newFactory(): StockBalanceFactory
    {
        return StockBalanceFactory::new();
    }

    public function save(array $options = []): never
    {
        throw new LogicException('Only StockBalances may write stock balances.');
    }

    public function delete(): never
    {
        throw new LogicException('Stock balances are retained.');
    }

    /** @param array<string,mixed> $extra */
    protected function incrementOrDecrement($column, $amount, $extra, $method): never
    {
        throw new LogicException('Only StockBalances may write stock balances.');
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): never
    {
        throw new LogicException('Only StockBalances may write stock balances.');
    }
}
