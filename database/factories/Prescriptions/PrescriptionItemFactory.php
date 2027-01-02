<?php

namespace Database\Factories\Prescriptions;

use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PrescriptionItem> */
final class PrescriptionItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'medicine_name_snapshot' => 'Synthetic item '.fake()->unique()->numerify('######'),
            'strength' => '1 demo unit', 'dose' => '1 demo unit', 'route' => 'Demo route',
            'frequency' => '1 demo interval', 'duration' => '1 demo day',
            'quantity' => '1.0000', 'quantity_unit' => 'demo unit', 'instructions' => 'Synthetic fixture only.',
        ];
    }

    public function forPrescription(Prescription $row): static
    {
        return $this->state(['clinic_id' => $row->clinic_id, 'prescription_id' => $row->id]);
    }
}
