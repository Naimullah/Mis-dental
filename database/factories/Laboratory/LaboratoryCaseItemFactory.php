<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryCaseItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryCaseItem> */
final class LaboratoryCaseItemFactory extends Factory
{
    protected $model = LaboratoryCaseItem::class;

    /**
     * Synthetic lines only. Pass clinic_id, an ordered case_id and a lab_service_id of that case's laboratory;
     * the currency must already exist.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['quantity' => '1', 'quoted_unit_cost' => '100', 'currency_code' => 'AFN'];
    }
}
