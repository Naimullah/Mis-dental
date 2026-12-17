<?php

namespace Database\Factories\Roles;

use App\Models\Roles\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A custom platform role by default.
 *
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => null,
            'code' => 'role_'.fake()->unique()->numberBetween(1, 999999),
            'name' => fake()->jobTitle(),
            'scope' => 'platform',
            'is_system' => false,
        ];
    }

    public function system(): static
    {
        return $this->state(['is_system' => true]);
    }

    public function forClinic(int $clinicId): static
    {
        return $this->state(['scope' => 'clinic', 'clinic_id' => $clinicId]);
    }
}
