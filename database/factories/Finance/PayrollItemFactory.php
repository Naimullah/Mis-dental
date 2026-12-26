<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PayrollItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollItem> */
class PayrollItemFactory extends Factory
{
    protected $model = PayrollItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'payroll_id' => 1,
            'item_type' => 'bonus',
            'description' => null,
            'amount' => '100.0000',
            'commission_entry_id' => null,
        ];
    }
}
