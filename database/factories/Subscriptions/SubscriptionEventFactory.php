<?php

namespace Database\Factories\Subscriptions;

use App\Models\Subscriptions\SubscriptionEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A synthetic first assignment. Pass `clinic_subscription_id` and `actor_user_id` through `state`.
 *
 * @extends Factory<SubscriptionEvent>
 */
final class SubscriptionEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'event_type' => 'assigned',
            'old_status' => null,
            'new_status' => 'active',
            'reason' => null,
            'occurred_at' => now()->utc()->startOfSecond(),
        ];
    }
}
