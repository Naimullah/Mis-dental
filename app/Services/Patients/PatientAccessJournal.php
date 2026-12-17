<?php

namespace App\Services\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAccessEvent;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Table 051: the only writer of the patient access journal. It records a decision the caller has
 * already made; it does not decide access and never turns a refusal into anything else.
 *
 * An allowed decision that cannot be recorded throws, so the caller fails closed. A refusal that
 * cannot be recorded returns null and is logged, so the caller still refuses. Record a refusal
 * outside any transaction that the refusal will roll back.
 */
final class PatientAccessJournal
{
    private const RECORDED = 'patient_access_events.recorded';

    public function __construct(
        private readonly BranchMembershipAccess $membership,
        private readonly AuditTrail $audit,
    ) {}

    /** The same decision asked for twice in one request is recorded once. */
    public function record(
        int $clinicId,
        int $branchId,
        int $patientId,
        PatientAccessAction $action,
        PatientAccessResult $result,
    ): ?PatientAccessEvent {
        try {
            return DB::transaction(
                fn (): ?PatientAccessEvent => $this->write($clinicId, $branchId, $patientId, $action, $result),
                3,
            );
        } catch (Throwable $exception) {
            if ($result === PatientAccessResult::Allowed) {
                throw $exception;
            }
            // The class only: a database message can carry values that do not belong in a log.
            Log::error('A refused patient access could not be recorded.', [
                'clinic_id' => $clinicId,
                'action' => $action->value,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function write(
        int $clinicId,
        int $branchId,
        int $patientId,
        PatientAccessAction $action,
        PatientAccessResult $result,
    ): ?PatientAccessEvent {
        $actor = $this->actor($clinicId);
        $branch = ClinicBranch::query()->where('clinic_id', $clinicId)->find($branchId);
        $known = $actor !== null && $branch !== null
            && Patient::query()->where('clinic_id', $clinicId)->whereKey($patientId)->exists()
            && ($result === PatientAccessResult::Denied || $this->membership->allows($actor, $branch));

        if (! $known) {
            // A refusal about something that cannot be tied to this clinic is not journalled;
            // the existing security audit covers it. Nothing is stored in its place.
            if ($result === PatientAccessResult::Denied) {
                return null;
            }

            throw new RuntimeException('The patient access event could not be tied to this clinic and branch.');
        }

        $attributes = [
            'clinic_id' => $clinicId,
            'branch_id' => $branchId,
            'patient_id' => $patientId,
            'user_id' => (int) $actor->getKey(),
            'action' => $action->value,
            'result' => $result->value,
            'purpose' => $action->purpose()->value,
        ];
        $decision = implode(':', $attributes);
        $recorded = (array) request()->attributes->get(self::RECORDED, []);

        // A rolled-back event is gone, or its ID now belongs to another decision: record again.
        $earlier = isset($recorded[$decision])
            ? PatientAccessEvent::query()->where($attributes)->whereKey($recorded[$decision])->first()
            : null;
        if ($earlier !== null) {
            return $earlier;
        }

        $event = (new PatientAccessEvent)->forceFill([
            ...$attributes,
            'occurred_at' => CarbonImmutable::now('UTC')->startOfSecond(),
        ]);
        if (! $event->save()) {
            throw new RuntimeException('The patient access event write was cancelled.');
        }
        $this->sign($actor, $event);
        request()->attributes->set(self::RECORDED, [...$recorded, $decision => $event->id]);

        return $event;
    }

    /** The signed-in clinic account, and only for a clinic it has a membership in, past or present. */
    private function actor(int $clinicId): ?User
    {
        $session = Auth::user();
        $actor = $session instanceof User
            ? User::query()->where('scope', 'clinic')->whereKey($session->getKey())->first()
            : null;

        return $actor !== null && UserBranchMembership::query()->where('clinic_id', $clinicId)
            ->where('user_id', $actor->getKey())->exists() ? $actor : null;
    }

    /** The signed record linked to the event. It holds identifiers, codes and the time only. */
    private function sign(User $actor, PatientAccessEvent $event): void
    {
        $logId = $this->audit->record(
            'patient_access_event.recorded',
            'patient_access_event',
            $event->id,
            $actor,
            result: $event->result === PatientAccessResult::Allowed ? 'success' : 'failure',
            clinicId: $event->clinic_id,
        );
        $this->audit->recordChanges($logId, [
            'branch_id' => [null, (string) $event->branch_id],
            'patient_id' => [null, (string) $event->patient_id],
            'user_id' => [null, (string) $event->user_id],
            'action' => [null, $event->action->value],
            'result' => [null, $event->result->value],
            'purpose' => [null, $event->purpose->value],
            'occurred_at' => [null, $event->occurred_at->toDateTimeString()],
        ]);
    }
}
