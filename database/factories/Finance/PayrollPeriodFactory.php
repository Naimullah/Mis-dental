<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PayrollPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollPeriod> */
class PayrollPeriodFactory extends Factory
{
    protected $model = PayrollPeriod::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'legal_entity_id' => 1,
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-31',
            'payment_due_on' => '2026-02-05',
            'status' => 'open',
        ];
    }
}
