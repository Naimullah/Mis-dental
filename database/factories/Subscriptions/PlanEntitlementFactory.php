<?php

namespace Database\Factories\Subscriptions;

use App\Models\Subscriptions\PlanEntitlement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic feature codes only; real codes are named in config/plan_features.php. Pass the `plan_id` of a draft plan
 * through `state`, because the database refuses rows for any other plan.
 *
 * @extends Factory<PlanEntitlement>
 */
final class PlanEntitlementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'feature_code' => 'synthetic_'.fake()->unique()->numberBetween(1, 1_000_000),
            'enabled' => true,
            'limit_value' => null,
        ];
    }
}
