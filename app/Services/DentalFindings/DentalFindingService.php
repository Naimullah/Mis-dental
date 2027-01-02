<?php

namespace App\Services\DentalFindings;

use App\Enums\DentalFindingStatus;
use App\Enums\ExaminationStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\DentalFindings\DentalFinding;
use App\Models\Examinations\Examination;
use App\Models\Users\User;
use App\Policies\DentalFindingPolicy;
use App\Policies\ExaminationPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Records, edits and withdraws dental findings of examinations. Findings of a draft examination may be added, edited
 * (severity and notes) and withdrawn by users with the permission; once the examination is signed or amended only its
 * examining dentist may add or withdraw, and nothing is ever edited or deleted. One transaction per action with the
 * examination and patient rows locked; audit records field names only, never the notes.
 */
final class DentalFindingService
{
    public function __construct(
        private readonly DentalFindingPolicy $policy,
        private readonly ExaminationPolicy $examinations,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<DentalFinding> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return DentalFinding::forBranch($branch->clinic_id, $branch->id)
            ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    public function detail(User $actor, ClinicBranch $branch, int $id): DentalFinding
    {
        return $this->visible($actor, $branch)->findOrFail($id);
    }

    /**
     * Finding codes a clinic may record: active, not archived and clinically reviewed (label matches the reviewed list).
     *
     * @return Collection<int, \stdClass>
     */
    public function usableCodes(): Collection
    {
        $reviewed = (array) config('finding-codes.reviewed_labels', []);

        return DB::table('finding_codes')->where('is_active', 1)->whereNull('deleted_at')->orderBy('code')->get(['code', 'english_name'])
            ->filter(fn ($row): bool => ($reviewed[$row->code] ?? null) === $row->english_name)->values();
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, array $data): DentalFinding
    {
        return $this->write($actor, $branch, 'create', null, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $id, array $data): DentalFinding
    {
        return $this->write($actor, $branch, 'update', $id, $data);
    }

    public function withdraw(User $actor, ClinicBranch $branch, int $id): DentalFinding
    {
        return $this->write($actor, $branch, 'withdraw', $id, []);
    }

    /**
     * @param  'create'|'update'|'withdraw'  $action
     * @param  array<string, mixed>  $data  Validated by DentalFindingRequest.
     */
    private function write(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): DentalFinding
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $row = $id === null ? new DentalFinding : $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
                $examinationId = $id === null ? (int) $data['examination_id'] : $row->examination_id;
                $examination = Examination::forBranch($branch->clinic_id, $branch->id)
                    ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'))->lockForUpdate()->findOrFail($examinationId);
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($examination->patient_id);
                if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $draft = $examination->status === ExaminationStatus::Draft;
                if (! $draft && $action === 'update') {
                    throw ValidationException::withMessages(['examination_id' => __('Findings of a signed examination cannot be edited.')]);
                }
                if (! $draft) {
                    abort_unless($this->examinations->isExaminer($actor, $branch, $examination->dentist_id), 403);
                }

                $surfaces = [];
                if ($action === 'create' && ! empty($data['surface_ids'])) {
                    $surfaces = array_map('intval', $data['surface_ids']);
                    if (empty($data['tooth_id']) || count($surfaces) > 32
                        || DB::table('tooth_surfaces')->whereIn('id', $surfaces)->count() !== count($surfaces)) {
                        throw ValidationException::withMessages(['surface_ids' => __('Select a tooth and valid, distinct surfaces.')]);
                    }
                }
                $previous = $id === null ? null : $row->status->value;
                if ($id === null) {
                    $row->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'examination_id' => $examination->id,
                        'patient_id' => $examination->patient_id, 'tooth_id' => $data['tooth_id'] ?? null, 'finding_code' => $data['finding_code'],
                        'surface_count' => count($surfaces), 'created_by' => $actor->id, 'status' => DentalFindingStatus::Recorded,
                        'recorded_at' => isset($data['recorded_at']) ? Carbon::createFromFormat('Y-m-d H:i:s', $data['recorded_at'], 'UTC') : Carbon::now('UTC')]);
                    $row->fill(array_intersect_key($data, array_flip(['severity', 'notes'])));
                    $this->validateNew($row);
                } else {
                    if ($row->status !== DentalFindingStatus::Recorded) {
                        throw ValidationException::withMessages(['status' => __('This finding is already withdrawn.')]);
                    }
                    if ($action === 'update') {
                        $row->fill(array_intersect_key($data, array_flip(['severity', 'notes'])));
                    } else {
                        $row->forceFill(['status' => DentalFindingStatus::Withdrawn, 'withdrawn_at' => Carbon::now('UTC'), 'withdrawn_by' => $actor->id]);
                    }
                }

                $fields = array_keys($row->getDirty());
                if (! $fields) {
                    return $row;
                }
                throw_unless($row->save(), new RuntimeException('Dental finding save failed.'));
                if ($surfaces !== []) {
                    DB::table('dental_finding_surfaces')->insert(array_map(fn (int $surface) => [
                        'clinic_id' => $branch->clinic_id, 'finding_id' => $row->id, 'surface_id' => $surface,
                    ], $surfaces));
                }
                $event = ['create' => 'created', 'update' => 'updated', 'withdraw' => 'withdrawn'][$action];
                $auditId = $this->audit->record('dental_finding.'.$event, 'dental_finding', $row->id, $actor, clinicId: $branch->clinic_id, branchId: $branch->id);
                $changes = ['status' => [$previous, $row->status->value]];
                foreach (['examination_id', 'patient_id', 'tooth_id', 'finding_code'] as $field) {
                    $changes[$field] = [null, (string) ($row->$field ?? 'none')];
                }
                $changes['severity'] = [null, $row->severity->value];
                foreach (array_diff($fields, array_keys($changes)) as $field) {
                    $changes[$field] = [null, 'changed'];
                }
                $this->audit->recordChanges($auditId, $changes);

                return $row;
            }, 3);
        } catch (QueryException) {
            // A SQL exception can contain bound clinical values. Never propagate its message or chain.
            throw new RuntimeException('Dental finding transaction failed.');
        }
    }

    private function validateNew(DentalFinding $row): void
    {
        if ($row->recorded_at->isFuture()) {
            throw ValidationException::withMessages(['recorded_at' => __('The finding time cannot be in the future.')]);
        }
        if (! $this->usableCodes()->contains('code', $row->finding_code)) {
            throw ValidationException::withMessages(['finding_code' => __('Select an active, reviewed finding code.')]);
        }
        if ($row->tooth_id !== null && ! DB::table('teeth')->where('id', $row->tooth_id)->exists()) {
            throw ValidationException::withMessages(['tooth_id' => __('Select a valid tooth.')]);
        }
        if (DentalFinding::where(['examination_id' => $row->examination_id, 'finding_code' => $row->finding_code, 'status' => 'recorded'])
            ->where(fn ($q) => $row->tooth_id === null ? $q->whereNull('tooth_id') : $q->where('tooth_id', $row->tooth_id))->exists()) {
            throw ValidationException::withMessages(['finding_code' => __('This finding is already recorded for this tooth.')]);
        }
    }
}
