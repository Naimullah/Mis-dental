<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\StockTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StockTransaction> */
final class StockTransactionFactory extends Factory
{
    protected $model = StockTransaction::class;

    public function definition(): array
    {
        return ['transaction_no' => 'ADJ-'.fake()->unique()->numerify('########')];
    }

    public function forBranch(int $clinic, int $branch): static
    {
        return $this->state(['clinic_id' => $clinic, 'branch_id' => $branch]);
    }
}
