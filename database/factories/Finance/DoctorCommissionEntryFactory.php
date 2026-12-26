<?php

namespace Database\Factories\Finance;

use App\Models\Finance\DoctorCommissionEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Supply a matching clinic, branch, dentist, contract and allocation from a finance fixture.
 *
 * @extends Factory<DoctorCommissionEntry>
 */
final class DoctorCommissionEntryFactory extends Factory
{
    protected $model = DoctorCommissionEntry::class;

    public function definition(): array
    {
        return ['procedure_id' => null, 'basis_amount' => '10.0000', 'rate_percent' => '15.00000',
            'earned_amount' => '1.5000', 'currency_code' => 'AFN', 'status' => 'accrued', 'accrued_on' => today()->toDateString()];
    }
}
