<?php

namespace Database\Factories\IdentityDocumentTypes;

use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic document types for tests. The country and code are guarded after creation and the country must already
 * exist, so pass `country_code` through `state` or `forCountry()`. No pattern by default.
 *
 * @extends Factory<IdentityDocumentType>
 */
class IdentityDocumentTypeFactory extends Factory
{
    protected $model = IdentityDocumentType::class;

    public function definition(): array
    {
        return [
            'code' => 'TYPE_'.strtoupper(fake()->unique()->bothify('????##')),
            'name' => 'Synthetic document '.fake()->unique()->numerify('####'),
            'optional_format_regex' => null,
            'is_active' => true,
        ];
    }

    public function forCountry(string $countryCode): static
    {
        return $this->state(['country_code' => $countryCode]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function withPattern(string $pattern): static
    {
        return $this->state(['optional_format_regex' => $pattern]);
    }
}
