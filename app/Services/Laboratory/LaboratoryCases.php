<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryCaseStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use App\Policies\LaboratoryCasePolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Orders, edits and moves laboratory cases of one branch. One transaction per action with the patient row locked, and
 * the audit record inside it names the event and the changed fields only, never anything typed. No money is stored or
 * posted here: what the clinic owes the laboratory stays separate from the patient's invoice. Nothing is deleted.
 */
final class LaboratoryCases
{
    /** Action name => [target state, audit event]. */
    private const ACTIONS = [
        'send' => [LaboratoryCaseStatus::Sent, 'sent'],
        'receive' => [LaboratoryCaseStatus::Received, 'received'],
        'fit' => [LaboratoryCaseStatus::Fitted, 'fitted'],
        'cancel' => [LaboratoryCaseStatus::Cancelled, 'cancelled'],
    ];

    public function __construct(
        private readonly LaboratoryCasePolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
        private readonly LaboratoryCaseHistory $history,
        private readonly LaboratoryCaseTeeth $teeth,
    ) {}

    /** @return Builder<LaboratoryCase> Cases of this branch whose patient the branch may see. */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return LaboratoryCase::query()->where('laboratory_cases.clinic_id', $branch->clinic_id)
            ->where('laboratory_cases.branch_id', $branch->id)
            ->whereIn('laboratory_cases.patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    /** The branch time zone, UTC when none is set or it is unknown. */
    public function zone(ClinicBranch $branch): string
    {
        $zone = (string) $branch->time_zone;
        try {
            return $zone !== '' ? (new DateTimeZone($zone))->getName() : 'UTC';
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /**
     * Pickers for the form: at most 20 matching open patients of the branch, and the linkable plan items of one of them.
     *
     * @return array{patients: list<array{id: int, patient_no: string, name: string}>, plan_items: list<array{id: int, name: string}>}
     */
    public function options(User $actor, ClinicBranch $branch, string $term, ?int $patientId): array
    {
        $this->policy->authorize($actor, $branch, 'view');
        abort_unless($this->policy->allows($actor, $branch, 'create') || $this->policy->allows($actor, $branch, 'update'), 403);

        $query = $this->patients->clinicalPatients($branch)->whereNotIn('status', [PatientStatus::Deceased->value, PatientStatus::Merged->value]);
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(first_name LIKE ? ESCAPE '!' OR last_name LIKE ? ESCAPE '!' OR patient_no LIKE ? ESCAPE '!')", [$like, $like, $like]);
        }
        $patients = array_values($query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(20)->get(['id', 'patient_no', 'first_name', 'last_name'])
            ->map(fn (Patient $patient): array => ['id' => (int) $patient->id, 'patient_no' => (string) $patient->getAttribute('patient_no'),
                'name' => trim($patient->getAttribute('first_name').' '.$patient->getAttribute('last_name'))])->all());

        $items = [];
        if ($patientId !== null && $this->policy->allows($actor, $branch, 'plan_items')
            && $this->patients->clinicalPatients($branch)->whereKey($patientId)->exists()) {
            $rows = $this->linkableItems($branch, $patientId)
                ->join('clinic_services as s', fn ($join) => $join->on('s.clinic_id', '=', 'i.clinic_id')->on('s.id', '=', 'i.clinic_service_id'))
                ->orderByDesc('i.id')->limit(50)->get(['i.id', 's.display_name']);
            foreach ($rows as $row) {
                $items[] = ['id' => (int) $row->id, 'name' => (string) $row->display_name];
            }
        }

        return ['patients' => $patients, 'plan_items' => $items];
    }

    /** @param array<string, mixed> $data Validated by LaboratoryCaseRequest. */
    public function create(User $actor, ClinicBranch $branch, array $data): LaboratoryCase
    {
        return DB::transaction(function () use ($actor, $branch, $data): LaboratoryCase {
            $branch = $this->authorized($actor, $branch, 'create');
            $patientId = (int) $data['patient_id'];
            $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()->find($patientId);
            if ($patient === null) {
                $this->fail('patient_id', 'Select a patient of this branch.');
            }
            $this->assertOpen($patient);

            $case = new LaboratoryCase($this->values($actor, $branch, $data));
            $case->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patientId,
                'case_no' => $data['case_no'], 'status' => LaboratoryCaseStatus::Ordered, 'created_at' => Carbon::now('UTC')]);
            $this->assertLaboratory($branch, $case->laboratory_id);
            $this->assertDentist($branch, $case->dentist_id);
            $this->assertPlanItem($actor, $branch, $case);
            $this->save($case);
            $this->record($actor, $case, 'created');
            $this->history->record($actor, $case, null);
            if (array_key_exists('tooth_ids', $data)) {
                $this->teeth->sync($actor, $branch, $case, $data['tooth_ids']);
            }

            return $case;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $id, array $data): LaboratoryCase
    {
        return DB::transaction(function () use ($actor, $branch, $id, $data): LaboratoryCase {
            $branch = $this->authorized($actor, $branch, 'update');
            [$case, $patient] = $this->locked($actor, $branch, $id);
            $this->assertOpen($patient);
            if (! in_array($case->status, [LaboratoryCaseStatus::Ordered, LaboratoryCaseStatus::Sent, LaboratoryCaseStatus::Received], true)) {
                $this->fail('status', 'This case can no longer be changed.');
            }
            $case->fill($this->values($actor, $branch, $data));
            $dirty = array_keys($case->getDirty());
            if ($case->status !== LaboratoryCaseStatus::Ordered && array_diff($dirty, ['expected_back_at', 'notes']) !== []) {
                $this->fail('status', 'After a case is sent, only the expected date and the notes can change.');
            }
            // Teeth are their own rows, so they can change when no column of the case does.
            if (array_key_exists('tooth_ids', $data)) {
                $this->teeth->sync($actor, $branch, $case, $data['tooth_ids']);
            }
            if ($dirty === []) {
                return $case;
            }
            // A laboratory or dentist retired later stays; only a newly chosen one is checked.
            if ($case->isDirty('laboratory_id')) {
                $this->assertLaboratory($branch, $case->laboratory_id);
                $this->assertNoLines($case);
            }
            if ($case->isDirty('dentist_id')) {
                $this->assertDentist($branch, $case->dentist_id);
            }
            if ($case->isDirty('plan_item_id')) {
                $this->assertPlanItem($actor, $branch, $case);
            }
            $this->assertExpected($case);
            $this->save($case);
            $this->record($actor, $case, 'updated', array_fill_keys($dirty, [null, 'changed']));

            return $case;
        }, 3);
    }

    /** Send, receive, fit or cancel. Only a cancellation takes a note. */
    public function act(User $actor, ClinicBranch $branch, int $id, string $action, ?string $note = null): LaboratoryCase
    {
        [$target, $event] = self::ACTIONS[$action] ?? throw new RuntimeException('Unknown laboratory case action.');

        return DB::transaction(function () use ($actor, $branch, $id, $action, $target, $event, $note): LaboratoryCase {
            $branch = $this->authorized($actor, $branch, 'update');
            [$case, $patient] = $this->locked($actor, $branch, $id);
            // Work can still arrive or be cancelled after the patient record closes.
            if (in_array($action, ['send', 'fit'], true)) {
                $this->assertOpen($patient);
            }
            $from = $case->status;
            $this->requireMove($from, $target);
            $case->status = $target;
            $now = Carbon::now('UTC')->startOfSecond();
            if ($action === 'send') {
                $this->assertLaboratory($branch, $case->laboratory_id, 'status');
                $this->assertDentist($branch, $case->dentist_id, 'status');
                $case->sent_at = $now;
                $this->assertExpected($case, 'status');
            } elseif ($action === 'receive') {
                $case->received_at = $now;
            }
            $this->save($case);
            $this->record($actor, $case, $event, ['status' => [$from->value, $target->value]]);
            $this->history->record($actor, $case, $from, $action === 'cancel' ? $this->note($actor, $branch, $note) : null);

            return $case;
        }, 3);
    }

    /** Closes a received or fitted case as a remake and orders a new one, linked to it, with the same instructions. */
    public function remake(User $actor, ClinicBranch $branch, int $id, string $caseNo, ?string $note = null): LaboratoryCase
    {
        return DB::transaction(function () use ($actor, $branch, $id, $caseNo, $note): LaboratoryCase {
            $branch = $this->authorized($actor, $branch, 'create', 'update');
            [$original, $patient] = $this->locked($actor, $branch, $id);
            $this->assertOpen($patient);
            $from = $original->status;
            $this->requireMove($from, LaboratoryCaseStatus::Remake);
            $original->status = LaboratoryCaseStatus::Remake;
            $this->save($original);
            $this->record($actor, $original, 'remake_requested', ['status' => [$from->value, LaboratoryCaseStatus::Remake->value]]);
            $this->history->record($actor, $original, $from, $this->note($actor, $branch, $note));

            // The laboratory and dentist are checked when the new case is edited or sent, not here.
            $case = new LaboratoryCase($original->only(['dentist_id', 'laboratory_id', 'plan_item_id', 'work_type',
                'material_specification', 'shade_code', 'authored_locale_code']));
            $case->forceFill(['clinic_id' => $original->clinic_id, 'branch_id' => $original->branch_id, 'patient_id' => $original->patient_id,
                'case_no' => $caseNo, 'status' => LaboratoryCaseStatus::Ordered, 'remake_of_case_id' => $original->id,
                'created_at' => Carbon::now('UTC')]);
            $this->save($case);
            $this->record($actor, $case, 'created');
            $this->history->record($actor, $case, null);
            $this->teeth->copy($actor, $original, $case);

            return $case;
        }, 3);
    }

    /** A history note is as sensitive as the case notes. */
    private function note(User $actor, ClinicBranch $branch, ?string $note): ?string
    {
        if ($note !== null) {
            $this->policy->authorize($actor, $branch, 'notes');
        }

        return $note;
    }

    /** Re-reads the branch and checks the actor against it. */
    private function authorized(User $actor, ClinicBranch $branch, string ...$actions): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
        $this->policy->authorize($actor, $branch, ...$actions);

        return $branch;
    }

    /** @return array{LaboratoryCase, Patient} */
    private function locked(User $actor, ClinicBranch $branch, int $id): array
    {
        $case = $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);

        return [$case, $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($case->patient_id)];
    }

    /**
     * The fillable values of the request: the expected date turned from branch time into UTC, notes only with their
     * permission, and no language without a specification.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(User $actor, ClinicBranch $branch, array $data): array
    {
        if (array_key_exists('notes', $data)) {
            if ($this->policy->allows($actor, $branch, 'notes')) {
                // Nothing to check.
            } elseif ($data['notes'] !== null) {
                abort(403);
            } else {
                unset($data['notes']);
            }
        }
        if (isset($data['expected_back_at'])) {
            $local = Carbon::createFromFormat('Y-m-d\TH:i', (string) $data['expected_back_at'], $this->zone($branch));
            if (! $local instanceof Carbon) {
                $this->fail('expected_back_at', 'Enter a valid date and time.');
            }
            $data['expected_back_at'] = $local->utc()->startOfMinute();
        }
        if (array_key_exists('material_specification', $data) && $data['material_specification'] === null) {
            $data['authored_locale_code'] = null;
        }

        return array_intersect_key($data, array_flip((new LaboratoryCase)->getFillable()));
    }

    private function assertOpen(Patient $patient): void
    {
        if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
            $this->fail('patient_id', 'This patient record is closed for editing.');
        }
    }

    private function assertLaboratory(ClinicBranch $branch, int $laboratoryId, string $field = 'laboratory_id'): void
    {
        if (! DB::table('dental_laboratories')->where(['id' => $laboratoryId, 'clinic_id' => $branch->clinic_id, 'status' => 'active'])
            ->whereNull('deleted_at')->sharedLock()->first()) {
            $this->fail($field, 'Choose an active laboratory of this clinic.');
        }
    }

    /** Lines name services of one laboratory, so they would not follow the case to another. */
    private function assertNoLines(LaboratoryCase $case): void
    {
        if (DB::table('laboratory_case_items')->where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])
            ->whereNull('deleted_at')->exists()) {
            $this->fail('laboratory_id', 'Remove the case lines before changing the laboratory.');
        }
    }

    private function assertDentist(ClinicBranch $branch, int $dentistId, string $field = 'dentist_id'): void
    {
        $today = Carbon::now($this->zone($branch))->format('Y-m-d');
        $assigned = DB::table('dentists')->where(['clinic_id' => $branch->clinic_id, 'id' => $dentistId, 'professional_status' => 'active'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('dentist_branch_assignments as a')->whereColumn('a.dentist_id', 'dentists.id')
                ->where('a.branch_id', $branch->id)->where('a.status', 'active')->where('a.starts_on', '<=', $today)
                ->where(fn ($open) => $open->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $today)))->exists();
        if (! $assigned) {
            $this->fail($field, 'Choose an active dentist assigned to this branch.');
        }
    }

    private function linkableItems(ClinicBranch $branch, int $patientId): \Illuminate\Database\Query\Builder
    {
        return DB::table('treatment_plan_items as i')->where(['i.clinic_id' => $branch->clinic_id, 'i.branch_id' => $branch->id,
            'i.patient_id' => $patientId])->whereIn('i.status', ['accepted', 'done']);
    }

    private function assertPlanItem(User $actor, ClinicBranch $branch, LaboratoryCase $case): void
    {
        if ($case->plan_item_id === null) {
            return;
        }
        $this->policy->authorize($actor, $branch, 'plan_items');
        if (! $this->linkableItems($branch, $case->patient_id)->where('i.id', $case->plan_item_id)->exists()) {
            $this->fail('plan_item_id', 'Choose an accepted or completed plan item of this patient at this branch.');
        }
    }

    private function assertExpected(LaboratoryCase $case, string $field = 'expected_back_at'): void
    {
        if ($case->sent_at !== null && $case->expected_back_at !== null && $case->expected_back_at->lessThan($case->sent_at)) {
            $this->fail($field, 'The expected date cannot be before the case is sent.');
        }
    }

    private function requireMove(LaboratoryCaseStatus $from, LaboratoryCaseStatus $to): void
    {
        if (! $from->canBecome($to)) {
            $this->fail('status', 'This status change is not allowed.');
        }
    }

    private function save(LaboratoryCase $case): void
    {
        try {
            if (! $case->save()) {
                throw new RuntimeException('Laboratory case write cancelled.');
            }
        } catch (UniqueConstraintViolationException) {
            $this->duplicate();
        } catch (QueryException $exception) {
            // SQLite raises the replace guard before the unique constraint.
            if (str_contains((string) $exception->getPrevious()?->getMessage(), 'Laboratory case already exists')) {
                $this->duplicate();
            }
            throw $exception;
        }
    }

    private function duplicate(): never
    {
        $this->fail('case_no', 'This case number is already used in this clinic.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, LaboratoryCase $case, string $event, array $changes = []): void
    {
        $log = $this->audit->record('clinic.laboratory_case_'.$event, 'laboratory_case', $case->id, $actor, clinicId: $case->clinic_id);
        if ($changes !== []) {
            $this->audit->recordChanges($log, $changes);
        }
    }
}
