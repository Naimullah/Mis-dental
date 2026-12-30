<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InventoryLot> */
final class InventoryLotFactory extends Factory
{
    protected $model = InventoryLot::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['lot_code' => fake()->unique()->bothify('LOT-????-#####'),
            'received_on' => today()->toDateString(), 'expiry_date' => today()->addYear()->toDateString()];
    }

    public function forItem(InventoryItem $item): static
    {
        return $this->state(['clinic_id' => $item->clinic_id, 'item_id' => $item->id]);
    }
}
