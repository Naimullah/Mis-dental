<?php

namespace App\Services\Notifications;

use App\Models\Appointments\Appointment;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Patients\PatientCommunicationMethodService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class DeliverySnapshot
{
    public function __construct(private PatientBranchAccessPolicy $patients,
        private PatientCommunicationMethodService $contacts, private NotificationRenderer $renderer) {}

    /** @return array{patient_id:int,template_id:int,locale_code_snapshot:string,recipient_masked:string,rendered_content_hash:string} */
    public function resolve(User $actor, ClinicBranch $branch, string $appointmentNo, string $event, string $channel): array
    {
        $key = config('notification-deliveries.fingerprint_key');
        if (! is_string($key) || strlen($key) < 32) {
            throw ValidationException::withMessages(['delivery' => __('Delivery fingerprinting is not configured.')]);
        }
        $appointment = Appointment::where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
            ->where('appointment_no', $appointmentNo)->where('status', $event === 'appointment_cancelled' ? 'cancelled' : 'confirmed')
            ->first(['id', 'patient_id', 'starts_at']);
        if (! $appointment) {
            $this->unavailable();
        }
        $patient = $this->patients->clinicalPatients($branch)->where('patients.status', 'active')
            ->find($appointment->patient_id, ['patients.id', 'patients.clinic_id', 'patients.preferred_locale_code']);
        if (! $patient) {
            $this->unavailable();
        }
        $method = $this->contacts->visible($actor, $branch, $appointment->patient_id)
            ->where('method_type', $channel === 'sms' ? 'phone' : $channel)->where('is_primary', true)
            ->whereNotNull('verified_at')->first(['id', 'normalized_value']);
        $recipient = $method?->getAttribute('normalized_value');
        if (! is_string($recipient) || ($channel === 'email' ? ! filter_var($recipient, FILTER_VALIDATE_EMAIL)
            : ! preg_match('/^\+?[0-9]{7,15}$/D', $recipient))) {
            $this->unavailable();
        }
        $clinic = Clinic::whereKey($branch->clinic_id)->where('status', 'active')->firstOrFail();
        $instant = CarbonImmutable::parse($appointment->getRawOriginal('starts_at'), 'UTC')
            ->setTimezone($branch->getAttribute('time_zone') ?: 'UTC');
        $message = $this->renderer->render($clinic, $patient, $event, $channel, [
            'appointment_date' => $instant->toDateString(),
            'appointment_time' => $instant->format('H:i'),
        ]);
        if (! $message) {
            $this->unavailable();
        }

        // Bind the rendered text to the source appointment and verified contact, even with identical masks.
        $canonical = json_encode([$clinic->id, $branch->id, $appointment->id, $appointment->patient_id,
            $method->getKey(), $recipient, $channel, $event, $message['template_id'], $message['locale_code'],
            $message['subject'], $message['body']], JSON_THROW_ON_ERROR);

        return [
            'patient_id' => $appointment->patient_id,
            'template_id' => $message['template_id'],
            'locale_code_snapshot' => $message['locale_code'],
            'recipient_masked' => $channel === 'email' ? '***@***' : '***'.substr($recipient, -2),
            'rendered_content_hash' => hash_hmac('sha256', $canonical, $key),
        ];
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['delivery' => __('Check the appointment, verified primary contact and active language template.')]);
    }
}
