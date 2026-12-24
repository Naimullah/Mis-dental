<?php

namespace Database\Factories\Countries;

use App\Models\Countries\CountryLocale;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic country language links only. Identity is guarded, so pass `country_code` and `locale_code` through
 * `state`; both must already exist. Not a default unless asked.
 *
 * @extends Factory<CountryLocale>
 */
class CountryLocaleFactory extends Factory
{
    public function definition(): array
    {
        return ['is_default' => false];
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }
}
