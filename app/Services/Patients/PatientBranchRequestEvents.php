<?php

namespace App\Services\Patients;

use App\Enums\PatientBranchRequestStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientBranchRequest;
use App\Models\Patients\PatientBranchRequestEvent;
use App\Models\Users\User;
use App\Policies\PatientBranchRequestEventPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PatientBranchRequestEvents
{
    public const TYPES = ['created', 'submitted', 'accepted', 'rejected', 'started', 'completed', 'cancelled', 'expired'];

    public function __construct(private PatientBranchRequestEventPolicy $policy, private AuditTrail $audit) {}

    /** Only the parent workflow calls this, after saving and before committing. */
    public function append(User $actor, ClinicBranch $branch, PatientBranchRequest $row, string $type, ?PatientBranchRequestStatus $from): void
    {
        abort_unless(DB::transactionLevel() > 0 && $this->policy->create($actor, $branch, $row, $type), 403);
        if (! $row->wasChanged('status') && ! $row->wasRecentlyCreated) {
            throw new RuntimeException('A saved request transition is required.');
        }

        $event = (new PatientBranchRequestEvent())->forceFill([
            'clinic_id' => $branch->clinic_id,
            'request_id' => $row->id,
            'actor_user_id' => $actor->id,
            'from_status' => $from?->value,
            'to_status' => $row->status->value,
            'event_type' => $type,
            'occurred_at' => now()->utc()->toDateTimeString(),
        ]);
        if (! $event->save()) {
            throw new RuntimeException('Request event could not be recorded.');
        }
        $log = $this->audit->record('patient_branch_request_event.'.$type, 'patient_branch_request_event',
            $event->id, $actor, clinicId: $branch->clinic_id);
        $this->audit->recordChanges($log, [
            'request_id' => [null, (string) $row->id],
            'status' => [$from?->value, $row->status->value],
        ]);
    }
}
