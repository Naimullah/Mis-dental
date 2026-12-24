<?php

namespace Database\Factories\Inventory;

use App\Enums\StockLocationStatus;
use App\Models\Inventory\StockLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StockLocation> */
final class StockLocationFactory extends Factory
{
    protected $model = StockLocation::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('LOC-####')),
            'name' => fake()->words(2, true),
            'location_type' => 'stockroom',
            'status' => StockLocationStatus::Active,
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId])
            ->afterMaking(fn (StockLocation $location, array $attributes) => $location->forceFill([
                'clinic_id' => $attributes['clinic_id'], 'branch_id' => $attributes['branch_id'],
            ]));
    }
}
