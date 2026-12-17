<?php

namespace Database\Factories\Permissions;

use App\Models\Permissions\Permission;
use App\Models\Permissions\PermissionTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The locale must already exist, so callers pass locale_code or rely on a seeded "en".
 *
 * @extends Factory<PermissionTranslation>
 */
class PermissionTranslationFactory extends Factory
{
    protected $model = PermissionTranslation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'permission_id' => Permission::factory(),
            'locale_code' => 'en',
            'display_name' => fake()->words(3, true),
            'description' => null,
        ];
    }
}
