<?php

namespace App\Services\TreatmentPlans;

use App\Enums\PatientStatus;
use App\Enums\SessionProcedureStatus;
use App\Enums\TreatmentSessionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\SessionProcedurePolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Adds, edits, performs, signs and voids the procedures of a treatment session, and carries out the session-link rules
 * for the session service (cancelling a session voids its planned procedures). The session's own dentist performs and
 * signs; creating and editing need only their permissions; voiding needs its permission and a written reason. One
 * transaction per action with the session and patient rows locked; every move writes its history event; audit records
 * ids, status and field names only, never the notes, the fee or the void reason. Nothing is deleted: a mistake is voided.
 * The teeth of a planned procedure ride on create and update (or a call of their own) and are set by ProcedureToothService.
 */
final class SessionProcedureService
{
    private const EVENTS = ['create' => 'created', 'update' => 'updated', 'perform' => 'performed', 'sign' => 'signed', 'void' => 'voided'];

    /**
     * Sets the teeth of a procedure only (a replace-all of the whole set).
     *
     * @param  array<string, mixed>  $data
     */
    public function setTeeth(User $actor, ClinicBranch $branch, int $sessionId, int $id, array $data): SessionProcedure
    {
        return $this->write($actor, $branch, $sessionId, 'teeth', $id, $data);
    }

    public function __construct(
        private readonly SessionProcedurePolicy $policy,
        private readonly TreatmentPlanPolicy $planPolicy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
        private readonly ProcedureToothService $teeth,
    ) {}

    /** The visible session of the branch (locked when asked). */
    public function session(User $actor, ClinicBranch $branch, int $sessionId, bool $lock = false): TreatmentSession
    {
        $this->policy->authorize($actor, $branch, 'view');
        $query = TreatmentSession::query()->where('treatment_sessions.clinic_id', $branch->clinic_id)->where('treatment_sessions.branch_id', $branch->id)
            ->whereIn('treatment_sessions.patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($sessionId);
    }

    /** @return Builder<SessionProcedure> */
    public function visible(User $actor, ClinicBranch $branch, int $sessionId): Builder
    {
        $session = $this->session($actor, $branch, $sessionId);

        return SessionProcedure::query()->where('session_procedures.clinic_id', $session->clinic_id)->where('session_procedures.session_id', $session->id);
    }

    public function detail(User $actor, ClinicBranch $branch, int $sessionId, int $id): SessionProcedure
    {
        $row = $this->visible($actor, $branch, $sessionId)->findOrFail($id);
        $row->makeVisible('notes');
        $row->setRelation('events', $row->events()->where('clinic_id', $branch->clinic_id)->get()->each->makeVisible('reason'));

        return $row;
    }

    /** @return array<string, int> Number of procedures of the session per status. */
    public function counts(TreatmentSession $session): array
    {
        $counts = array_fill_keys(SessionProcedureStatus::values(), 0);
        foreach (DB::table('session_procedures')->where(['clinic_id' => $session->clinic_id, 'session_id' => $session->id])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $counts[(string) $status] = (int) $n;
        }

        return $counts;
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, int $sessionId, array $data): SessionProcedure
    {
        return $this->write($actor, $branch, $sessionId, 'create', null, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $sessionId, int $id, array $data): SessionProcedure
    {
        return $this->write($actor, $branch, $sessionId, 'update', $id, $data);
    }

    /** @param array<string, mixed> $data */
    public function act(User $actor, ClinicBranch $branch, int $sessionId, string $action, int $id, array $data = []): SessionProcedure
    {
        return $this->write($actor, $branch, $sessionId, $action, $id, $data);
    }

    /** @param array<string, mixed> $data Validated by SessionProcedureRequest. */
    private function write(User $actor, ClinicBranch $branch, int $sessionId, string $action, ?int $id, array $data): SessionProcedure
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $sessionId, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $toothIds = array_key_exists('tooth_ids', $data) ? array_values(array_map('intval', (array) $data['tooth_ids'])) : null;
                unset($data['tooth_ids']);
                $session = $this->session($actor, $branch, $sessionId, true);
                if (in_array($action, SessionProcedurePolicy::DENTIST_ACTIONS, true)) {
                    abort_unless($this->planPolicy->isPrimaryDentist($actor, $branch, $session->dentist_id), 403);
                }
                if (($data['plan_item_id'] ?? null) !== null) {
                    abort_unless($this->policy->mayViewPlanItems($actor, $branch), 403);
                }
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($session->patient_id);
                $row = $id === null ? new SessionProcedure : SessionProcedure::where(['clinic_id' => $session->clinic_id, 'session_id' => $session->id])->lockForUpdate()->findOrFail($id);
                // A closed patient (deceased or merged) gets no new procedure or move; only a planned one can still be voided.
                $closed = in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true);
                if ($closed && ! ($action === 'void' && $row->status === SessionProcedureStatus::Planned)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                if ($action === 'teeth') {
                    $this->teeth->sync($actor, $branch, $session, $row, $toothIds ?? []);

                    return $row;
                }

                $changed = [];
                $previous = null;
                $reason = null;
                if ($action === 'create') {
                    $this->requireSession($session, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress]);
                    $row->fill(array_intersect_key($data, array_flip(['plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code', 'notes'])));
                    $now = Carbon::now('UTC');
                    $row->forceFill(['clinic_id' => $session->clinic_id, 'session_id' => $session->id, 'status' => SessionProcedureStatus::Planned,
                        'performed_at' => $now, 'created_by' => $actor->id, 'created_at' => $now]);
                    $this->validateContent($session, $row);
                    $changed = ['plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code', 'notes'];
                } else {
                    $previous = $row->status->value;
                    if ($action === 'update') {
                        $allowed = match ($row->status) {
                            SessionProcedureStatus::Planned => ['plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code', 'notes'],
                            SessionProcedureStatus::Performed => ['notes'],
                            default => throw ValidationException::withMessages(['status' => __('A signed or voided procedure cannot be changed.')]),
                        };
                        if (array_diff_key($data, array_flip($allowed)) !== []) {
                            throw ValidationException::withMessages(['status' => __('Only the notes can change once a procedure is performed.')]);
                        }
                        $this->requireSession($session, $row->status === SessionProcedureStatus::Planned
                            ? [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress]
                            : [TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed]);
                        $row->fill($data);
                        $changed = array_keys($row->getDirty());
                        if ($changed === [] && ! ($toothIds !== null && $this->teeth->differs($row, $toothIds))) {
                            throw ValidationException::withMessages(['session_procedure' => __('Nothing to change.')]);
                        }
                        if ($changed !== []) {
                            $this->validateContent($session, $row);
                        }
                    } else {
                        $target = match ($action) {
                            'perform' => SessionProcedureStatus::Performed,
                            'sign' => SessionProcedureStatus::Signed,
                            default => SessionProcedureStatus::EnteredInError,
                        };
                        if (! $row->status->canBecome($target)) {
                            throw ValidationException::withMessages(['status' => __('Invalid session procedure transition.')]);
                        }
                        $now = Carbon::now('UTC');
                        if ($action === 'perform') {
                            $this->requireSession($session, [TreatmentSessionStatus::InProgress]);
                            $row->performed_at = $now;
                        } elseif ($action === 'sign') {
                            $this->requireSession($session, [TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed]);
                            $row->forceFill(['signed_at' => $now, 'signed_by' => $actor->id]);
                        } else {
                            $this->requireSession($session, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed]);
                            $reason = (string) ($data['reason'] ?? '');
                            $this->requireUnbilled($row);
                        }
                        $row->status = $target;
                        $changed = array_values(array_diff(array_keys($row->getDirty()), ['status', 'updated_at']));
                    }
                }

                if ($action !== 'update' || $changed !== []) {
                    throw_unless($row->save(), new RuntimeException('Session procedure save failed.'));
                    if ($action !== 'update') {
                        $this->event($row, $previous, $row->status->value, $actor->id, $reason);
                    }
                    $this->record($actor, (int) $branch->clinic_id, $row, $action, $previous, $changed);
                }
                if ($toothIds !== null && in_array($action, ['create', 'update'], true)) {
                    $this->teeth->sync($actor, $branch, $session, $row, $toothIds);
                }

                return $row;
            }, 3);
        } catch (QueryException) {
            // A SQL exception can contain bound clinical values and fees. Never propagate its message or chain.
            throw new RuntimeException('Session procedure transaction failed.');
        }
    }

    /** @param list<TreatmentSessionStatus> $allowed */
    private function requireSession(TreatmentSession $session, array $allowed): void
    {
        if (! in_array($session->status, $allowed, true)) {
            throw ValidationException::withMessages(['session_id' => __('The treatment session is not in a state that allows this.')]);
        }
    }

    /** Rules that read other tables: service, currency, fee decimals, one currency per session and the plan item. */
    private function validateContent(TreatmentSession $session, SessionProcedure $row): void
    {
        if ($row->getKey() === null || $row->isDirty('clinic_service_id')) {
            $active = DB::table('clinic_services')->where(['clinic_id' => $session->clinic_id, 'id' => $row->clinic_service_id, 'is_active' => 1])->exists();
            if (! $active) {
                throw ValidationException::withMessages(['clinic_service_id' => __('Choose an active clinic service.')]);
            }
        }
        $currency = DB::table('currencies')->where(['code' => $row->currency_code, 'is_active' => 1])->first(['minor_units']);
        if ($currency === null) {
            throw ValidationException::withMessages(['currency_code' => __('Choose an active currency.')]);
        }
        $fee = (string) ($row->getAttributes()['actual_fee'] ?? '0');
        $decimals = str_contains($fee, '.') ? strlen(rtrim(substr($fee, (int) strpos($fee, '.') + 1), '0')) : 0;
        if ($decimals > (int) $currency->minor_units) {
            throw ValidationException::withMessages(['actual_fee' => __('This currency does not allow that many decimal places.')]);
        }
        $other = DB::table('session_procedures')->where(['clinic_id' => $session->clinic_id, 'session_id' => $session->id])->where('status', '!=', 'entered_in_error')
            ->when($row->getKey() !== null, fn ($q) => $q->where('id', '!=', $row->getKey()))->where('currency_code', '!=', $row->currency_code)->exists();
        if ($other) {
            throw ValidationException::withMessages(['currency_code' => __('All procedures of a treatment session use one currency.')]);
        }
        if ($row->plan_item_id !== null && ($row->getKey() === null || $row->isDirty(['plan_item_id', 'clinic_service_id', 'currency_code']))) {
            $item = $session->plan_id === null ? null : DB::table('treatment_plan_items')
                ->where(['clinic_id' => $session->clinic_id, 'plan_id' => $session->plan_id, 'patient_id' => $session->patient_id, 'id' => $row->plan_item_id, 'status' => 'accepted'])
                ->first(['clinic_service_id', 'currency_code']);
            if ($item === null) {
                throw ValidationException::withMessages(['plan_item_id' => __('Choose an accepted item of the session treatment plan.')]);
            }
            if ((int) $item->clinic_service_id !== (int) $row->clinic_service_id || $item->currency_code !== $row->currency_code) {
                throw ValidationException::withMessages(['plan_item_id' => __('The service and currency must match the plan item.')]);
            }
        }
    }

    /** A billed procedure is taken off its invoice, or the invoice voided, before it is marked entered in error. */
    private function requireUnbilled(SessionProcedure $row): void
    {
        $billed = DB::table('invoice_items as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->where('l.procedure_id', $row->id)->where('i.status', '!=', 'void')->exists();
        if ($billed) {
            throw ValidationException::withMessages(['status' => __('This procedure is on an invoice. Remove it from the invoice or void the invoice first.')]);
        }
    }

    /**
     * Session-link rule: cancelling a session voids its planned procedures in the same transaction (the session service
     * has already refused to cancel while a performed or signed one exists).
     */
    public function voidPlanned(User $actor, TreatmentSession $session): void
    {
        $rows = SessionProcedure::where(['clinic_id' => $session->clinic_id, 'session_id' => $session->id, 'status' => 'planned'])->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $row->status = SessionProcedureStatus::EnteredInError;
            throw_unless($row->save(), new RuntimeException('Session procedure save failed.'));
            $this->event($row, 'planned', 'entered_in_error', $actor->id, __('The treatment session was cancelled.'));
            $this->record($actor, (int) $session->clinic_id, $row, 'void', 'planned', []);
        }
    }

    private function event(SessionProcedure $row, ?string $from, string $to, int $actorId, ?string $reason = null): void
    {
        DB::table('session_procedure_events')->insert(['clinic_id' => $row->clinic_id, 'procedure_id' => $row->id, 'from_status' => $from, 'to_status' => $to,
            'actor_id' => $actorId, 'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'), 'reason' => $reason]);
    }

    /** @param list<string> $changed */
    private function record(User $actor, int $clinicId, SessionProcedure $row, string $action, ?string $previous, array $changed): void
    {
        $auditId = $this->audit->record('session_procedure.'.self::EVENTS[$action], 'session_procedure', $row->id, $actor, clinicId: $clinicId);
        $changes = ['status' => [$previous, $row->status->value]];
        if ($action === 'create') {
            $changes['session_id'] = [null, (string) $row->session_id];
        }
        // Field names only: never the notes, the fee or the void reason.
        foreach (array_diff($changed, array_keys($changes)) as $field) {
            $changes[$field] = [null, 'changed'];
        }
        $this->audit->recordChanges($auditId, $changes);
    }
}
