<?php

namespace Database\Factories\PublicHolidays;

use App\Enums\PublicHolidayStatus;
use App\Models\PublicHolidays\PublicHoliday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic holidays for tests: nationwide, a draft, with a unique name. The country must already exist (pass
 * `forCountry()` or a state), and an area must belong to the same country.
 *
 * @extends Factory<PublicHoliday>
 */
class PublicHolidayFactory extends Factory
{
    protected $model = PublicHoliday::class;

    public function definition(): array
    {
        return [
            'country_code' => 'AF',
            'administrative_area_id' => null,
            'holiday_date' => fake()->dateTimeBetween('2030-01-01', '2030-12-31')->format('Y-m-d'),
            'name' => 'Synthetic holiday '.fake()->unique()->numerify('#####'),
            'status' => PublicHolidayStatus::Draft,
        ];
    }

    public function forCountry(string $countryCode): static
    {
        return $this->state(['country_code' => $countryCode]);
    }

    public function forArea(int $areaId): static
    {
        return $this->state(['administrative_area_id' => $areaId]);
    }

    public function confirmed(): static
    {
        return $this->state(['status' => PublicHolidayStatus::Confirmed]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => PublicHolidayStatus::Cancelled]);
    }
}
