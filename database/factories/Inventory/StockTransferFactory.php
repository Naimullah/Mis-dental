<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\StockTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id, requested_by and two stock locations of that clinic.
 *
 * @extends Factory<StockTransfer>
 */
class StockTransferFactory extends Factory
{
    protected $model = StockTransfer::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['transfer_no' => 'TR-'.fake()->unique()->numerify('######'), 'status' => 'requested'];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (StockTransfer $transfer): void {
            $transfer->forceFill(['status' => $transfer->status]);
        });
    }
}
