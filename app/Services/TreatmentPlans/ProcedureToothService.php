<?php

namespace App\Services\TreatmentPlans;

use App\Enums\SessionProcedureStatus;
use App\Enums\TreatmentSessionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Policies\SessionProcedurePolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets the teeth a session procedure covers. Called by the session procedure service inside its transaction (the
 * session, patient and procedure rows are already locked and the closed-patient rule already applied). Teeth are draft
 * data only while the procedure is planned in a planned or in-progress session; afterwards the database freezes them.
 * The whole set is replaced in one call: tooth view is always needed, tooth create to add and tooth update to remove.
 * Audit records the procedure and tooth ids only.
 */
final class ProcedureToothService
{
    public function __construct(private readonly SessionProcedurePolicy $policy, private readonly AuditTrail $audit) {}

    /** @return list<int> The tooth ids of a procedure, ascending. */
    public function ids(int $clinicId, int $procedureId): array
    {
        $ids = DB::table('procedure_teeth')->where(['clinic_id' => $clinicId, 'procedure_id' => $procedureId])->orderBy('tooth_id')->pluck('tooth_id')->all();

        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /** @param list<int> $wanted */
    public function differs(SessionProcedure $row, array $wanted): bool
    {
        $existing = $this->ids((int) $row->clinic_id, (int) $row->id);
        $wanted = array_values(array_unique($wanted));
        sort($wanted);

        return $existing !== $wanted;
    }

    /**
     * @param  list<int>  $wanted
     * @return int The number of links added and removed.
     */
    public function sync(User $actor, ClinicBranch $branch, TreatmentSession $session, SessionProcedure $row, array $wanted): int
    {
        $wanted = array_values(array_unique($wanted));
        $existing = $this->ids((int) $row->clinic_id, (int) $row->id);
        $add = array_values(array_diff($wanted, $existing));
        $remove = array_values(array_diff($existing, $wanted));
        $this->policy->authorizeTeeth($actor, $branch, $add !== [], $remove !== []);
        if ($add === [] && $remove === []) {
            return 0;
        }
        if ($row->status !== SessionProcedureStatus::Planned) {
            throw ValidationException::withMessages(['status' => __('The teeth of a procedure can change only while it is planned.')]);
        }
        if (! in_array($session->status, [TreatmentSessionStatus::Planned, TreatmentSessionStatus::InProgress], true)) {
            throw ValidationException::withMessages(['session_id' => __('The treatment session is not in a state that allows this.')]);
        }
        if ($add !== [] && DB::table('teeth')->whereIn('id', $add)->count() !== count($add)) {
            throw ValidationException::withMessages(['tooth_ids' => __('Choose teeth from the tooth list.')]);
        }

        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
        foreach ($remove as $tooth) {
            DB::table('procedure_teeth')->where(['clinic_id' => $row->clinic_id, 'procedure_id' => $row->id, 'tooth_id' => $tooth])->delete();
            $this->record($actor, (int) $row->clinic_id, (int) $row->id, 'removed', [(string) $tooth, null]);
        }
        foreach ($add as $tooth) {
            DB::table('procedure_teeth')->insert(['procedure_id' => $row->id, 'tooth_id' => $tooth, 'clinic_id' => $row->clinic_id, 'created_by' => $actor->id, 'created_at' => $now]);
            $this->record($actor, (int) $row->clinic_id, (int) $row->id, 'added', [null, (string) $tooth]);
        }

        return count($add) + count($remove);
    }

    /** @param array{0: string|null, 1: string|null} $change */
    private function record(User $actor, int $clinicId, int $procedureId, string $event, array $change): void
    {
        $auditId = $this->audit->record('procedure_tooth.'.$event, 'procedure_tooth', $procedureId, $actor, clinicId: $clinicId);
        $this->audit->recordChanges($auditId, ['tooth_id' => $change]);
    }
}
