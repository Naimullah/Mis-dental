<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PaymentMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PaymentMethod> */
class PaymentMethodFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify('METHOD_########'),
            'english_name' => 'Test payment method',
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
