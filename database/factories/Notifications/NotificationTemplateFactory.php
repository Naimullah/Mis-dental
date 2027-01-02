<?php

namespace Database\Factories\Notifications;

use App\Models\Clinics\Clinic;
use App\Models\Notifications\NotificationTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NotificationTemplate> */
final class NotificationTemplateFactory extends Factory
{
    protected $model = NotificationTemplate::class;

    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'event_code' => 'appointment_reminder',
            'channel' => 'email',
            'locale_code' => 'en',
            'subject' => 'Appointment at {{clinic_name}}',
            'body_template' => 'Demo appointment on {{appointment_date}} at {{appointment_time}}.',
            'is_active' => false,
        ];
    }
}
