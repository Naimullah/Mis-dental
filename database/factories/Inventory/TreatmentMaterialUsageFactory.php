<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\TreatmentMaterialUsage;
use App\Models\TreatmentPlans\TreatmentSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TreatmentMaterialUsage> */
final class TreatmentMaterialUsageFactory extends Factory
{
    protected $model = TreatmentMaterialUsage::class;

    public function definition(): array
    {
        return ['quantity_base' => '1.0000', 'unit_cost_snapshot' => '2.5000'];
    }

    public function forSession(TreatmentSession $session): static
    {
        return $this->state(['clinic_id' => $session->clinic_id, 'session_id' => $session->id]);
    }
}
