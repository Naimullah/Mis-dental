<?php

namespace App\Services\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\TreatmentPlanStatus;
use App\Enums\TreatmentSessionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Policies\TreatmentSessionPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\ClinicRooms\ClinicRoomService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Plans, edits, starts, completes, signs and cancels treatment sessions, and carries out the plan-link rule for the plan
 * service (cancelling or rejecting a plan cancels its planned sessions). Create and edit are for holders of the
 * permission; starting, completing and signing are only for the session's own dentist; cancelling needs only its
 * permission. One transaction per action with the patient row locked; every move writes its history event; audit records
 * ids, status and field names only, never the clinical notes. Nothing is deleted. A signed session is final.
 */
final class TreatmentSessionService
{
    private const EVENTS = ['create' => 'created', 'update' => 'updated', 'start' => 'started', 'complete' => 'completed', 'sign' => 'signed', 'cancel' => 'cancelled'];

    public function __construct(
        private readonly TreatmentSessionPolicy $policy,
        private readonly TreatmentPlanPolicy $planPolicy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly ClinicRoomService $rooms,
        private readonly SessionProcedureService $procedures,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<TreatmentSession> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return TreatmentSession::query()->where('treatment_sessions.clinic_id', $branch->clinic_id)->where('treatment_sessions.branch_id', $branch->id)
            ->whereIn('treatment_sessions.patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    public function detail(User $actor, ClinicBranch $branch, int $id): TreatmentSession
    {
        $row = $this->visible($actor, $branch)->findOrFail($id);
        $row->setRelation('events', $row->events()->where('clinic_id', $branch->clinic_id)->get());

        return $row;
    }

    /** @return array<string, int> Number of sessions of the plan per status. */
    public function counts(TreatmentPlan $plan): array
    {
        $counts = array_fill_keys(TreatmentSessionStatus::values(), 0);
        foreach (DB::table('treatment_sessions')->where(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $counts[(string) $status] = (int) $n;
        }

        return $counts;
    }

    /** @return array<string, int> Number of procedures of the session per status. */
    public function procedureCounts(TreatmentSession $session): array
    {
        return $this->procedures->counts($session);
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, array $data): TreatmentSession
    {
        return $this->write($actor, $branch, 'create', null, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $id, array $data): TreatmentSession
    {
        return $this->write($actor, $branch, 'update', $id, $data);
    }

    public function act(User $actor, ClinicBranch $branch, string $action, int $id): TreatmentSession
    {
        return $this->write($actor, $branch, $action, $id, []);
    }

    /** @param array<string, mixed> $data Validated by TreatmentSessionRequest. */
    private function write(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): TreatmentSession
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $row = $id === null ? new TreatmentSession : $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
                if (in_array($action, TreatmentSessionPolicy::DENTIST_ACTIONS, true)) {
                    abort_unless($this->planPolicy->isPrimaryDentist($actor, $branch, $row->dentist_id), 403);
                }
                if (($data['plan_id'] ?? null) !== null) {
                    abort_unless($this->policy->mayViewPlans($actor, $branch), 403);
                }
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()
                    ->findOrFail($id === null ? (int) ($data['patient_id'] ?? 0) : $row->patient_id);
                // A closed patient (deceased or merged) gets no new session or move, but an open session can still be cancelled.
                if ($action !== 'cancel' && in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $changed = [];
                $previous = null;
                if ($action === 'create') {
                    $row->fill(array_intersect_key($data, array_flip(['plan_id', 'appointment_id', 'dentist_id', 'room_id', 'clinical_notes'])));
                    $row->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient->id,
                        'status' => TreatmentSessionStatus::Planned, 'created_by' => $actor->id, 'created_at' => Carbon::now('UTC')]);
                    $this->validateLinks($branch, $row);
                    $changed = array_keys(array_filter($row->getAttributes(), static fn ($value, $key) => $value !== null && in_array($key,
                        ['plan_id', 'appointment_id', 'room_id', 'clinical_notes'], true), ARRAY_FILTER_USE_BOTH));
                } else {
                    $previous = $row->status->value;
                    if ($action === 'update') {
                        $allowed = match ($row->status) {
                            TreatmentSessionStatus::Planned => ['plan_id', 'appointment_id', 'dentist_id', 'room_id', 'clinical_notes'],
                            TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed => ['clinical_notes'],
                            default => throw ValidationException::withMessages(['status' => __('A signed or cancelled session cannot be changed.')]),
                        };
                        if (array_diff_key($data, array_flip($allowed)) !== []) {
                            throw ValidationException::withMessages(['status' => __('Only the clinical notes can change once a session has started.')]);
                        }
                        $row->fill($data);
                        $changed = array_keys($row->getDirty());
                        if ($changed === []) {
                            throw ValidationException::withMessages(['treatment_session' => __('Nothing to change.')]);
                        }
                        $this->validateLinks($branch, $row);
                    } else {
                        $target = match ($action) {
                            'start' => TreatmentSessionStatus::InProgress,
                            'complete' => TreatmentSessionStatus::Completed,
                            'sign' => TreatmentSessionStatus::Signed,
                            default => TreatmentSessionStatus::Cancelled,
                        };
                        if (! $row->status->canBecome($target)) {
                            throw ValidationException::withMessages(['status' => __('Invalid treatment session transition.')]);
                        }
                        $now = Carbon::now('UTC');
                        if ($action === 'start') {
                            $this->assertCanStart($branch, $row);
                            $row->started_at = $now;
                        } elseif ($action === 'complete') {
                            $this->assertProcedures('complete', $row);
                            $row->completed_at = $now;
                        } elseif ($action === 'sign') {
                            $this->assertProcedures('sign', $row);
                            $row->forceFill(['signed_at' => $now, 'signed_by' => $actor->id]);
                        } else {
                            $this->assertProcedures('cancel', $row);
                            $this->procedures->voidPlanned($actor, $row);
                        }
                        $row->status = $target;
                        $changed = array_values(array_diff(array_keys($row->getDirty()), ['status', 'updated_at']));
                    }
                }

                throw_unless($row->save(), new RuntimeException('Treatment session save failed.'));
                if ($action !== 'update') {
                    $this->event($row, $previous, $row->status->value, $actor->id);
                }
                $this->record($actor, (int) $branch->clinic_id, $row, $action, $previous, $changed);

                return $row;
            }, 3);
        } catch (QueryException $error) {
            // A SQL exception can contain bound clinical values. Never propagate its message or chain.
            if (str_contains($error->getMessage(), 'treatment_sessions.clinic_id, treatment_sessions.appointment_id')) {
                throw ValidationException::withMessages(['appointment_id' => __('This appointment already has a treatment session.')]);
            }
            throw new RuntimeException('Treatment session transaction failed.');
        }
    }

    /** Rules that read other tables: dentist, treatment plan, appointment, room. Only what is new or changed is checked. */
    private function validateLinks(ClinicBranch $branch, TreatmentSession $row): void
    {
        $new = $row->getKey() === null;
        if ($new || $row->isDirty('dentist_id')) {
            $this->assertDentistAssigned($branch, (int) $row->dentist_id);
        }
        if ($row->plan_id !== null && ($new || $row->isDirty('plan_id'))) {
            $plan = DB::table('treatment_plans')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $row->patient_id, 'id' => $row->plan_id])->value('status');
            if (! in_array($plan, [TreatmentPlanStatus::Accepted->value, TreatmentPlanStatus::InProgress->value], true)) {
                throw ValidationException::withMessages(['plan_id' => __('Choose an accepted or running treatment plan of this patient.')]);
            }
        }
        if ($row->appointment_id !== null && ($new || $row->isDirty('appointment_id'))) {
            $valid = DB::table('appointments')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $row->patient_id, 'id' => $row->appointment_id])
                ->whereNull('deleted_at')->whereIn('status', ['confirmed', 'arrived', 'in_treatment', 'completed'])->lockForUpdate()->exists();
            if (! $valid) {
                throw ValidationException::withMessages(['appointment_id' => __('Select an eligible appointment for this patient.')]);
            }
            $taken = TreatmentSession::query()->where(['clinic_id' => $branch->clinic_id, 'appointment_id' => $row->appointment_id])->where('status', '!=', 'cancelled')
                ->when($row->exists, fn ($query) => $query->whereKeyNot($row->id))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['appointment_id' => __('This appointment already has a treatment session.')]);
            }
        }
        if ($row->room_id !== null && ($new || $row->isDirty('room_id')) && ! $this->rooms->usable((int) $branch->clinic_id, (int) $branch->id, (int) $row->room_id)) {
            throw ValidationException::withMessages(['room_id' => __('Select an active room of this branch.')]);
        }
    }

    private function assertDentistAssigned(ClinicBranch $branch, int $dentistId): void
    {
        $today = Carbon::now('UTC')->setTimezone($branch->time_zone ?: 'UTC')->toDateString();
        $assigned = DB::table('dentist_branch_assignments as a')->join('dentists as d', 'd.id', '=', 'a.dentist_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.dentist_id' => $dentistId,
                'a.status' => 'active', 'd.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active',
                'e.clinic_id' => $branch->clinic_id, 'e.status' => 'active'])
            ->where('a.starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->exists();
        if (! $assigned) {
            throw ValidationException::withMessages(['dentist_id' => __('The dentist must be active and assigned to this branch.')]);
        }
    }

    /** A session starts only while its dentist is still assigned, its plan runs and its appointment is arrived or in treatment. */
    private function assertCanStart(ClinicBranch $branch, TreatmentSession $row): void
    {
        $this->assertDentistAssigned($branch, (int) $row->dentist_id);
        if ($row->plan_id !== null) {
            $plan = DB::table('treatment_plans')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->plan_id])->value('status');
            if ($plan !== TreatmentPlanStatus::InProgress->value) {
                throw ValidationException::withMessages(['plan_id' => __('The treatment plan must be in progress to start this session.')]);
            }
        }
        if ($row->appointment_id !== null) {
            $ready = DB::table('appointments')->where(['clinic_id' => $branch->clinic_id, 'id' => $row->appointment_id])->whereNull('deleted_at')
                ->whereIn('status', ['arrived', 'in_treatment'])->exists();
            if (! $ready) {
                throw ValidationException::withMessages(['appointment_id' => __('The appointment must be arrived or in treatment to start this session.')]);
            }
        }
    }

    /**
     * Procedure rules (table 79): a session is completed only when no procedure is still planned, signed only when every
     * procedure is signed or voided, and cancelled only when none is performed or signed (planned ones are then voided).
     */
    private function assertProcedures(string $action, TreatmentSession $row): void
    {
        $counts = $this->procedures->counts($row);
        if ($action === 'complete' && $counts['planned'] > 0) {
            throw ValidationException::withMessages(['procedures' => __('Perform or void the planned procedures first.')]);
        }
        if ($action === 'sign' && $counts['planned'] + $counts['performed'] > 0) {
            throw ValidationException::withMessages(['procedures' => __('Sign or void the unsigned procedures first.')]);
        }
        if ($action === 'cancel' && $counts['performed'] + $counts['signed'] > 0) {
            throw ValidationException::withMessages(['status' => __('A session with performed procedures cannot be cancelled. Void them first.')]);
        }
    }

    /** Plan-link rule: cancelling or rejecting a plan cancels its planned sessions in the same transaction. */
    public function cancelPlanned(User $actor, TreatmentPlan $plan): void
    {
        $sessions = TreatmentSession::where(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id, 'status' => 'planned'])->orderBy('id')->lockForUpdate()->get();
        foreach ($sessions as $session) {
            $this->procedures->voidPlanned($actor, $session);
            $session->status = TreatmentSessionStatus::Cancelled;
            throw_unless($session->save(), new RuntimeException('Treatment session save failed.'));
            $this->event($session, 'planned', 'cancelled', $actor->id);
            $this->record($actor, (int) $plan->clinic_id, $session, 'cancel', 'planned', []);
        }
    }

    private function event(TreatmentSession $session, ?string $from, string $to, int $actorId): void
    {
        DB::table('treatment_session_events')->insert(['clinic_id' => $session->clinic_id, 'session_id' => $session->id, 'from_status' => $from,
            'to_status' => $to, 'actor_id' => $actorId, 'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
    }

    /** @param list<string> $changed */
    private function record(User $actor, int $clinicId, TreatmentSession $row, string $action, ?string $previous, array $changed): void
    {
        $auditId = $this->audit->record('treatment_session.'.self::EVENTS[$action], 'treatment_session', $row->id, $actor, clinicId: $clinicId);
        $changes = ['status' => [$previous, $row->status->value]];
        if ($action === 'create') {
            $changes += ['branch_id' => [null, (string) $row->branch_id], 'patient_id' => [null, (string) $row->patient_id], 'dentist_id' => [null, (string) $row->dentist_id]];
        }
        // Field names only: never the clinical notes.
        foreach (array_diff($changed, array_keys($changes)) as $field) {
            $changes[$field] = [null, 'changed'];
        }
        $this->audit->recordChanges($auditId, $changes);
    }
}
