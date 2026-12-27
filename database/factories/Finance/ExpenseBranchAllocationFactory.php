<?php

namespace Database\Factories\Finance;

use App\Models\Finance\ExpenseBranchAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExpenseBranchAllocation> */
class ExpenseBranchAllocationFactory extends Factory
{
    protected $model = ExpenseBranchAllocation::class;

    /**
     * The expense and branch must be given: the database checks that they agree.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['clinic_id' => 1, 'share_percent' => '100'];
    }
}
