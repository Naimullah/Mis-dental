<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentHoldStatus;
use App\Models\Appointments\AppointmentHold;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Called inside a scheduling transaction after branch authorization. */
trait RecordsAppointmentHolds
{
    private function expireDueHolds(User $actor, ClinicBranch $branch): void
    {
        if (! Schema::hasTable('appointment_holds')) {
            return;
        }

        $due = AppointmentHold::forBranch((int) $branch->clinic_id, (int) $branch->getKey())
            ->where('status', AppointmentHoldStatus::Held->value)->whereRaw('expires_at <= CURRENT_TIMESTAMP')
            ->lockForUpdate()->get(['id', 'clinic_id', 'branch_id', 'status']);
        foreach ($due as $hold) {
            $hold->status = AppointmentHoldStatus::Expired;
            if (! $hold->save()) {
                throw new RuntimeException('Appointment hold expiry failed.');
            }
            $this->recordHold($actor, $hold, 'expired', ['status' => ['held', 'expired']]);
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function recordHold(User $actor, AppointmentHold $hold, string $event, array $changes): void
    {
        $log = $this->audit->record('appointment_hold.'.$event, 'appointment_hold', $hold->id, $actor, clinicId: $hold->clinic_id);
        $this->audit->recordChanges($log, ['branch_id' => [null, (string) $hold->branch_id], ...$changes]);
    }
}
