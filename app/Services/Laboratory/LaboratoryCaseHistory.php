<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryCaseStatus;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseEvent;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Appends the status history of a case. Call it inside the transaction of the action that changed the case, after
 * the case is saved. The audit record names the states only, never the note.
 */
final class LaboratoryCaseHistory
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function record(User $actor, LaboratoryCase $case, ?LaboratoryCaseStatus $from, ?string $note = null): void
    {
        $event = new LaboratoryCaseEvent;
        $event->forceFill(['clinic_id' => $case->clinic_id, 'case_id' => $case->id, 'previous_status' => $from,
            'new_status' => $case->status, 'actor_user_id' => $actor->id, 'note' => $note, 'occurred_at' => Carbon::now('UTC')]);
        if (! $event->save()) {
            throw new RuntimeException('Laboratory case event write cancelled.');
        }
        $log = $this->audit->record('clinic.laboratory_case_event_created', 'laboratory_case_event', $event->id, $actor, clinicId: $case->clinic_id);
        $this->audit->recordChanges($log, ['status' => [$from?->value, $case->status->value]]);
    }
}
