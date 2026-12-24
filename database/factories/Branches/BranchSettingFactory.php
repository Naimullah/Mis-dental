<?php

namespace Database\Factories\Branches;

use App\Models\Branches\BranchSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Every override is empty (inherited) by default. Pass clinic_id and branch_id of one clinic.
 *
 * @extends Factory<BranchSetting>
 */
class BranchSettingFactory extends Factory
{
    protected $model = BranchSetting::class;

    public function definition(): array
    {
        return array_fill_keys(BranchSetting::OVERRIDES, null);
    }
}
