<?php

namespace Database\Factories\Appointments;

use App\Models\Appointments\AppointmentEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic events only. The database refuses an event that does not continue the appointment's history or does not
 * match its current status, so pass `clinic_id`, `branch_id`, `appointment_id`, `actor_user_id` and matching statuses
 * (or use `forAppointment`). The default is the booking event of a confirmed appointment.
 *
 * @extends Factory<AppointmentEvent>
 */
class AppointmentEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'previous_status' => null,
            'new_status' => 'confirmed',
            'occurred_at' => '2026-12-18 08:00:00',
            'note' => null,
        ];
    }

    public function forAppointment(int $clinicId, int $branchId, int $appointmentId, int $actorId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId, 'appointment_id' => $appointmentId, 'actor_user_id' => $actorId]);
    }

    public function move(?string $from, string $to): static
    {
        return $this->state(['previous_status' => $from, 'new_status' => $to]);
    }
}
