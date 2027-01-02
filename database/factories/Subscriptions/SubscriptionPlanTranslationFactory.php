<?php

namespace Database\Factories\Subscriptions;

use App\Models\Subscriptions\SubscriptionPlanTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic text only. Pass the `plan_id` of a plan that is not retired, and an existing `locale_code`, through
 * `state`.
 *
 * @extends Factory<SubscriptionPlanTranslation>
 */
final class SubscriptionPlanTranslationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'display_name' => 'Synthetic plan name',
            'public_description' => null,
        ];
    }
}
