<?php

namespace Database\Factories\ExchangeRates;

use App\Models\ExchangeRates\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExchangeRate> */
class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    /**
     * The two currencies must already exist.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'base_currency_code' => 'USD',
            'quote_currency_code' => 'AFN',
            'exchange_rate' => '70.5',
            'rate_date' => '2026-01-15',
            'source_name' => 'Synthetic source '.fake()->unique()->numerify('#####'),
        ];
    }
}
