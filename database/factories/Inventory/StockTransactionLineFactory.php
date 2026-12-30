<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StockTransactionLine> */
final class StockTransactionLineFactory extends Factory
{
    protected $model = StockTransactionLine::class;

    public function definition(): array
    {
        return ['quantity_delta_base' => '1.0000', 'unit_cost_snapshot' => '2.5000'];
    }

    public function forTransaction(StockTransaction $header): static
    {
        return $this->state(['clinic_id' => $header->clinic_id, 'transaction_id' => $header->id]);
    }
}
