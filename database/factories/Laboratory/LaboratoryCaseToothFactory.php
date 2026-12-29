<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryCaseTooth;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryCaseTooth> */
final class LaboratoryCaseToothFactory extends Factory
{
    protected $model = LaboratoryCaseTooth::class;

    /**
     * A link has nothing of its own to invent. Pass clinic_id, an ordered case_id of that clinic and a tooth_id.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [];
    }
}
