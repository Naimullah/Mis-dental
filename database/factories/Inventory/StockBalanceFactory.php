<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockTransactionLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StockBalance> */
final class StockBalanceFactory extends Factory
{
    protected $model = StockBalance::class;

    // Use make() for expected values. Only the ledger service persists balances.
    public function definition(): array
    {
        return ['quantity_base' => '0.0000', 'updated_at' => now()->utc(), 'lot_id' => null];
    }

    public function forLine(StockTransactionLine $line): static
    {
        return $this->state($line->only(['clinic_id', 'stock_location_id', 'item_id', 'lot_id']));
    }
}
