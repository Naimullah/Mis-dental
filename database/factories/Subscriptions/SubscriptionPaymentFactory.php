<?php

namespace Database\Factories\Subscriptions;

use App\Models\Subscriptions\SubscriptionPayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SubscriptionPayment> */
final class SubscriptionPaymentFactory extends Factory
{
    /** Use for($term, 'subscription') and supply an active currency when overriding USD. */
    public function definition(): array
    {
        return ['payment_reference' => 'DEMO-'.Str::ulid(), 'amount' => '10.0000', 'currency_code' => 'USD',
            'idempotency_key' => hash('sha256', (string) Str::uuid()), 'status' => 'pending'];
    }
}
