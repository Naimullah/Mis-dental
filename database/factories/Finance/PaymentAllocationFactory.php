<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PaymentAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PaymentAllocation> */
class PaymentAllocationFactory extends Factory
{
    // Supply matching clinic, posted payment and issued invoice from the fixture.
    public function definition(): array
    {
        return ['applied_amount' => '1.0000', 'currency_code' => 'AFN', 'applied_at' => now()->utc()];
    }
}
