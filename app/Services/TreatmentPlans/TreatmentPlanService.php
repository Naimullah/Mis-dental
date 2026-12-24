<?php

namespace App\Services\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\TreatmentPlanStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Makes a treatment plan and moves it through its named actions (edit while draft, propose, accept, reject, start,
 * complete, cancel, and a new version of an accepted plan). The primary dentist makes the dentist actions; accepting or
 * rejecting records the patient's decision; cancelling needs only its permission. One transaction per action with the
 * patient row locked; every move writes its history event; the plan number is made here and never typed. Audit records
 * ids, status and field names only, never the notes. Nothing is deleted. Finished plans are never changed.
 */
final class TreatmentPlanService
{
    private const EVENTS = ['create' => 'created', 'update' => 'updated', 'propose' => 'proposed', 'accept' => 'accepted', 'reject' => 'rejected',
        'start' => 'started', 'complete' => 'completed', 'cancel' => 'cancelled', 'revise' => 'created'];

    public function __construct(
        private readonly TreatmentPlanPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
        private readonly TreatmentPlanItemService $items,
        private readonly TreatmentSessionService $sessions,
    ) {}

    /** @return Builder<TreatmentPlan> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return TreatmentPlan::forBranch($branch->clinic_id, $branch->id)
            ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    public function detail(User $actor, ClinicBranch $branch, int $id): TreatmentPlan
    {
        $row = $this->visible($actor, $branch)->findOrFail($id);
        $row->setRelation('events', $row->events()->where('clinic_id', $branch->clinic_id)->get());

        return $row;
    }

    /**
     * Given consents of the patient that can back a plan (treatment-type templates only).
     *
     * @return list<array{id: int, consent_type: string, given_at: string}>
     */
    public function usableConsents(ClinicBranch $branch, int $patientId): array
    {
        $rows = DB::table('patient_consents as c')->join('consent_template_versions as v', 'v.id', '=', 'c.template_version_id')
            ->join('consent_templates as t', 't.id', '=', 'v.template_id')
            ->where(['c.clinic_id' => $branch->clinic_id, 'c.patient_id' => $patientId, 'c.consent_status' => 'given'])
            ->whereIn('t.consent_type', (array) config('treatment-plans.consent_types', []))->orderBy('c.id')
            ->get(['c.id', 't.consent_type', 'c.given_at']);
        $consents = [];
        foreach ($rows as $row) {
            $consents[] = ['id' => (int) $row->id, 'consent_type' => (string) $row->consent_type, 'given_at' => (string) $row->given_at];
        }

        return $consents;
    }

    public function consentIsGiven(TreatmentPlan $plan): bool
    {
        return $plan->consent_id !== null && collect($this->usableConsents(ClinicBranch::findOrFail($plan->branch_id), $plan->patient_id))
            ->contains('id', $plan->consent_id);
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, array $data): TreatmentPlan
    {
        return $this->write($actor, $branch, 'create', null, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $id, array $data): TreatmentPlan
    {
        return $this->write($actor, $branch, 'update', $id, $data);
    }

    /** @param array<string, mixed> $data */
    public function act(User $actor, ClinicBranch $branch, string $action, int $id, array $data = []): TreatmentPlan
    {
        return $this->write($actor, $branch, $action, $id, $data);
    }

    /** @param array<string, mixed> $data Validated by TreatmentPlanRequest. */
    private function write(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): TreatmentPlan
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $row = $id === null ? new TreatmentPlan : $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
                $dentistId = $id === null ? (int) ($data['primary_dentist_id'] ?? 0) : $row->primary_dentist_id;
                if (in_array($action, TreatmentPlanPolicy::DENTIST_ACTIONS, true)) {
                    abort_unless($this->policy->isPrimaryDentist($actor, $branch, $dentistId), 403);
                }
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()
                    ->findOrFail($id === null ? (int) ($data['patient_id'] ?? 0) : $row->patient_id);
                // A closed patient (deceased or merged) gets no new plan or move, but an open plan can still be cancelled.
                if ($action !== 'cancel' && in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $previous = $id === null ? null : $row->status->value;
                $changed = [];
                $supersedes = null;
                $source = null;
                if ($id === null || $action === 'revise') {
                    $source = $action === 'revise' ? $row : null;
                    $row = new TreatmentPlan;
                    $values = $source === null ? $data : ['primary_dentist_id' => $source->primary_dentist_id, 'notes' => $source->notes,
                        'consent_id' => $source->consent_id, 'plan_date' => Carbon::now('UTC')->setTimezone($branch->time_zone ?: 'UTC')->toDateString()];
                    if ($source !== null) {
                        $this->assertCanRevise($source);
                        $supersedes = $source->id;
                        if ($values['consent_id'] !== null && ! $this->consentIsGiven($source)) {
                            $values['consent_id'] = null;
                        }
                    }
                    $row->fill(array_intersect_key($values, array_flip(['primary_dentist_id', 'plan_date', 'notes', 'consent_id'])));
                    $row->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient->id,
                        'plan_no' => $this->nextPlanNo($branch->clinic_id), 'status' => TreatmentPlanStatus::Draft, 'supersedes_plan_id' => $supersedes,
                        'created_by' => $actor->id, 'created_at' => Carbon::now('UTC')]);
                    $this->validateContent($branch, $row);
                    $action = $source === null ? 'create' : 'revise';
                    $previous = null;
                } elseif ($action === 'update') {
                    $this->requireStatus($row, TreatmentPlanStatus::Draft);
                    $given = array_intersect_key($data, array_flip(['primary_dentist_id', 'plan_date', 'notes', 'consent_id']));
                    if ($given === []) {
                        throw ValidationException::withMessages(['treatment_plan' => __('Nothing to change.')]);
                    }
                    $row->fill($given);
                    $changed = array_keys($row->getDirty());
                    $this->validateContent($branch, $row);
                } else {
                    $target = match ($action) {
                        'propose' => TreatmentPlanStatus::Proposed,
                        'accept' => TreatmentPlanStatus::Accepted,
                        'reject' => TreatmentPlanStatus::Rejected,
                        'start' => TreatmentPlanStatus::InProgress,
                        'complete' => TreatmentPlanStatus::Completed,
                        default => TreatmentPlanStatus::Cancelled,
                    };
                    if (! $row->status->canBecome($target)) {
                        throw ValidationException::withMessages(['status' => __('Invalid treatment plan transition.')]);
                    }
                    if ($action === 'propose' && array_key_exists('consent_id', $data)) {
                        $row->consent_id = $data['consent_id'];
                    }
                    // Plan-link rules: a plan needs items to be proposed, a proposed item to be accepted, and no open item to be completed.
                    $counts = $this->items->counts($row);
                    $needs = match ($action) {
                        'propose' => $counts['proposed'] + $counts['accepted'] + $counts['done'] === 0 ? __('Add at least one treatment plan item first.') : null,
                        'accept' => $counts['proposed'] === 0 ? __('The plan has no proposed item to accept.') : null,
                        'complete' => $counts['proposed'] + $counts['accepted'] > 0 ? __('Finish or cancel every open item first.') : null,
                        default => null,
                    };
                    if ($needs !== null) {
                        throw ValidationException::withMessages(['items' => $needs]);
                    }
                    // Plan-link rules for sessions: no running or unsigned session when cancelling or rejecting; none open when completing.
                    $sessionCounts = $this->sessions->counts($row);
                    $blocked = match ($action) {
                        'reject', 'cancel' => $sessionCounts['in_progress'] + $sessionCounts['completed'] > 0 ? __('Sign or cancel the running and completed sessions first.') : null,
                        'complete' => $sessionCounts['planned'] + $sessionCounts['in_progress'] + $sessionCounts['completed'] > 0 ? __('Sign or cancel every open session first.') : null,
                        default => null,
                    };
                    if ($blocked !== null) {
                        throw ValidationException::withMessages(['sessions' => $blocked]);
                    }
                    // Proposing, accepting and starting need the patient's consent to be still given.
                    if (in_array($action, ['propose', 'accept', 'start'], true) && ! $this->consentIsGiven($row)) {
                        throw ValidationException::withMessages(['consent_id' => __('A given treatment consent of this patient is required.')]);
                    }
                    $row->status = $target;
                    $changed = array_values(array_diff(array_keys($row->getDirty()), ['status']));
                }

                throw_unless($row->save(), new RuntimeException('Treatment plan save failed.'));
                if ($previous === null || $previous !== $row->status->value) {
                    $this->event($row, $previous, $row->status->value, $actor);
                }
                $this->record($actor, $branch, $row, $action, $previous, $changed);
                if ($action === 'revise' && $source !== null) {
                    $this->items->copyOpen($actor, $source, $row);
                } elseif ($action === 'accept') {
                    $this->items->acceptProposed($actor, $row);
                } elseif ($action === 'reject' || $action === 'cancel') {
                    $this->items->cancelOpen($actor, $row);
                    $this->sessions->cancelPlanned($actor, $row);
                }

                // A new version that is accepted replaces the plan it supersedes in the same transaction.
                if ($action === 'accept' && $row->supersedes_plan_id !== null) {
                    $old = TreatmentPlan::forBranch($branch->clinic_id, $branch->id)->lockForUpdate()->findOrFail($row->supersedes_plan_id);
                    if (! $old->status->canBecome(TreatmentPlanStatus::Superseded)) {
                        throw ValidationException::withMessages(['status' => __('Invalid treatment plan transition.')]);
                    }
                    $oldStatus = $old->status->value;
                    $old->status = TreatmentPlanStatus::Superseded;
                    throw_unless($old->save(), new RuntimeException('Treatment plan save failed.'));
                    $this->event($old, $oldStatus, 'superseded', $actor);
                    $this->record($actor, $branch, $old, 'supersede', $oldStatus, []);
                }

                return $row;
            }, 3);
        } catch (QueryException) {
            // A SQL exception can contain bound clinical values. Never propagate its message or chain.
            throw new RuntimeException('Treatment plan transaction failed.');
        }
    }

    private function assertCanRevise(TreatmentPlan $source): void
    {
        if (! $source->status->canBeRevised()) {
            throw ValidationException::withMessages(['status' => __('Only an accepted or running plan can have a new version.')]);
        }
        if (TreatmentPlan::where('clinic_id', $source->clinic_id)->where('supersedes_plan_id', $source->id)->exists()) {
            throw ValidationException::withMessages(['status' => __('This plan already has a new version.')]);
        }
    }

    private function requireStatus(TreatmentPlan $row, TreatmentPlanStatus $status): void
    {
        if ($row->status !== $status) {
            throw ValidationException::withMessages(['status' => __('Only a draft treatment plan can be edited.')]);
        }
    }

    /** Next number like TP-000001 for the clinic, with the clinic row locked so two plans never share a number. */
    private function nextPlanNo(int $clinicId): string
    {
        Clinic::query()->lockForUpdate()->findOrFail($clinicId);
        $highest = DB::table('treatment_plans')->where('clinic_id', $clinicId)->where('plan_no', 'like', 'TP-%')
            ->pluck('plan_no')->map(fn ($no): int => ctype_digit(substr((string) $no, 3)) ? (int) substr((string) $no, 3) : 0)->max();

        return 'TP-'.str_pad((string) (((int) $highest) + 1), 6, '0', STR_PAD_LEFT);
    }

    /** Rules that read other tables: dentist, plan date and consent. */
    private function validateContent(ClinicBranch $branch, TreatmentPlan $row): void
    {
        $today = Carbon::now('UTC')->setTimezone($branch->time_zone ?: 'UTC')->toDateString();
        if ($row->plan_date > $today) {
            throw ValidationException::withMessages(['plan_date' => __('The plan date cannot be in the future.')]);
        }
        if ($row->isDirty('primary_dentist_id') || $row->getKey() === null) {
            $assigned = DB::table('dentist_branch_assignments as a')->join('dentists as d', 'd.id', '=', 'a.dentist_id')
                ->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->where(['a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.dentist_id' => $row->primary_dentist_id,
                    'a.status' => 'active', 'd.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active',
                    'e.clinic_id' => $branch->clinic_id, 'e.status' => 'active'])
                ->where('a.starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today))->exists();
            if (! $assigned) {
                throw ValidationException::withMessages(['primary_dentist_id' => __('The dentist must be active and assigned to this branch.')]);
            }
        }
        if ($row->consent_id !== null && ! collect($this->usableConsents($branch, (int) $row->patient_id))->contains('id', (int) $row->consent_id)) {
            throw ValidationException::withMessages(['consent_id' => __('A given treatment consent of this patient is required.')]);
        }
    }

    private function event(TreatmentPlan $plan, ?string $from, string $to, User $actor): void
    {
        DB::table('treatment_plan_events')->insert(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->id, 'from_status' => $from,
            'to_status' => $to, 'actor_id' => $actor->id, 'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
    }

    /** @param list<string> $changed */
    private function record(User $actor, ClinicBranch $branch, TreatmentPlan $row, string $action, ?string $previous, array $changed): void
    {
        $name = $action === 'supersede' ? 'superseded' : self::EVENTS[$action];
        $auditId = $this->audit->record('treatment_plan.'.$name, 'treatment_plan', $row->id, $actor, clinicId: $branch->clinic_id);
        $changes = ['status' => [$previous, $row->status->value]];
        if (in_array($action, ['create', 'revise'], true)) {
            foreach (['branch_id', 'patient_id', 'primary_dentist_id', 'consent_id', 'supersedes_plan_id'] as $field) {
                $changes[$field] = [null, (string) ($row->$field ?? 'none')];
            }
            $changed = ['notes', 'plan_date'];
        }
        foreach (array_diff($changed, array_keys($changes)) as $field) {
            $changes[$field] = [null, 'changed'];
        }
        $this->audit->recordChanges($auditId, $changes);
    }
}
