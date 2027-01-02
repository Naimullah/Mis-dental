<?php

namespace Database\Factories\Notifications;

use App\Models\Notifications\NotificationDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NotificationDelivery> */
final class NotificationDeliveryFactory extends Factory
{
    /** Supply all four linked IDs from the same synthetic clinic.
     * @return array<string,mixed>
     */
    public function definition(): array
    {
        return [
            'channel' => 'email', 'recipient_masked' => '***@***',
            'provider_ref' => bin2hex(random_bytes(20)), 'status' => 'queued',
            'attempted_at' => now()->utc()->toDateTimeString(), 'locale_code_snapshot' => 'en',
            'rendered_content_hash' => hash_hmac('sha256', 'Synthetic delivery', random_bytes(32)),
        ];
    }
}
