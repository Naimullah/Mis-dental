<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PayrollBranchAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollBranchAllocation> */
class PayrollBranchAllocationFactory extends Factory
{
    protected $model = PayrollBranchAllocation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['clinic_id' => 1, 'payroll_id' => 1, 'branch_id' => 1, 'share_percent' => '100.00000'];
    }
}
