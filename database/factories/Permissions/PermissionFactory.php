<?php

namespace Database\Factories\Permissions;

use App\Models\Permissions\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Custom definitions only: system permissions come from the code catalog.
 *
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'custom.sample_'.fake()->unique()->numberBetween(1, 1_000_000),
            'description' => fake()->sentence(),
            'sensitivity' => 'low',
        ];
    }
}
