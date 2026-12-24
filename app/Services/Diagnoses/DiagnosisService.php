<?php

namespace App\Services\Diagnoses;

use App\Enums\DiagnosisStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Examinations\Examination;
use App\Models\Users\User;
use App\Policies\DiagnosisPolicy;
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
 * Records a diagnosis and moves it through its named actions (confirm, resolve, mark entered in error). Only the
 * diagnosing dentist acts, with the matching permission; content is never edited and nothing is deleted. One transaction
 * per action with the patient row locked; every move writes its history event; audit records ids, status and field names
 * only, never the code or the text.
 */
final class DiagnosisService
{
    private const EVENTS = ['create' => 'created', 'confirm' => 'confirmed', 'resolve' => 'resolved', 'void' => 'voided'];

    public function __construct(
        private readonly DiagnosisPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<Diagnosis> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return Diagnosis::forBranch($branch->clinic_id, $branch->id)
            ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    public function detail(User $actor, ClinicBranch $branch, int $id): Diagnosis
    {
        $row = $this->visible($actor, $branch)->findOrFail($id);
        $row->setRelation('events', $row->events()->where('clinic_id', $branch->clinic_id)->get());

        return $row;
    }

    /**
     * Diagnosis codes that may be recorded: active, not archived and clinically reviewed (label matches the reviewed list).
     *
     * @return Collection<int, \stdClass>
     */
    public function usableCodes(): Collection
    {
        $reviewed = (array) config('diagnosis-codes.reviewed_labels', []);

        return DB::table('diagnosis_codes')->where('is_active', 1)->whereNull('deleted_at')->orderBy('code')->get(['code', 'english_name'])
            ->filter(fn ($row): bool => ($reviewed[$row->code] ?? null) === $row->english_name)->values();
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, array $data): Diagnosis
    {
        return $this->write($actor, $branch, 'create', null, $data);
    }

    public function confirm(User $actor, ClinicBranch $branch, int $id): Diagnosis
    {
        return $this->write($actor, $branch, 'confirm', $id, []);
    }

    public function resolve(User $actor, ClinicBranch $branch, int $id): Diagnosis
    {
        return $this->write($actor, $branch, 'resolve', $id, []);
    }

    public function void(User $actor, ClinicBranch $branch, int $id): Diagnosis
    {
        return $this->write($actor, $branch, 'void', $id, []);
    }

    /**
     * @param  'create'|'confirm'|'resolve'|'void'  $action
     * @param  array<string, mixed>  $data  Validated by DiagnosisRequest.
     */
    private function write(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): Diagnosis
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $row = $id === null ? new Diagnosis : $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
                $dentistId = $id === null ? (int) $data['dentist_id'] : $row->dentist_id;
                abort_unless($this->policy->isDiagnosingDentist($actor, $branch, $dentistId), 403);
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()
                    ->findOrFail($id === null ? (int) $data['patient_id'] : $row->patient_id);
                if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $previous = $id === null ? null : $row->status->value;
                if ($id === null) {
                    $row->fill(array_intersect_key($data, array_flip(['dentist_id', 'examination_id', 'tooth_id', 'diagnosis_code', 'diagnosis_text', 'authored_locale_code'])));
                    $row->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient->id,
                        'created_by' => $actor->id, 'status' => DiagnosisStatus::Provisional, 'created_at' => Carbon::now('UTC')]);
                    $this->validateNew($branch, $row);
                } else {
                    $target = match ($action) {
                        'confirm' => DiagnosisStatus::Confirmed,
                        'resolve' => DiagnosisStatus::Resolved,
                        default => DiagnosisStatus::EnteredInError,
                    };
                    if (! $row->status->canBecome($target)) {
                        throw ValidationException::withMessages(['status' => __('Invalid diagnosis transition.')]);
                    }
                    $row->status = $target;
                }

                $fields = array_keys($row->getDirty());
                throw_unless($row->save(), new RuntimeException('Diagnosis save failed.'));
                DB::table('diagnosis_events')->insert(['clinic_id' => $row->clinic_id, 'diagnosis_id' => $row->id, 'from_status' => $previous,
                    'to_status' => $row->status->value, 'actor_id' => $actor->id, 'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
                $auditId = $this->audit->record('diagnosis.'.self::EVENTS[$action], 'diagnosis', $row->id, $actor, clinicId: $branch->clinic_id);
                $changes = ['status' => [$previous, $row->status->value]];
                foreach (['branch_id', 'patient_id', 'dentist_id', 'examination_id', 'tooth_id'] as $field) {
                    $changes[$field] = [null, (string) ($row->$field ?? 'none')];
                }
                foreach (array_diff($fields, array_keys($changes)) as $field) {
                    $changes[$field] = [null, 'changed'];
                }
                $this->audit->recordChanges($auditId, $changes);

                return $row;
            }, 3);
        } catch (QueryException) {
            // A SQL exception can contain bound clinical values. Never propagate its message or chain.
            throw new RuntimeException('Diagnosis transaction failed.');
        }
    }

    private function validateNew(ClinicBranch $branch, Diagnosis $row): void
    {
        $date = Carbon::now('UTC')->setTimezone($branch->time_zone ?: 'UTC')->toDateString();
        $assigned = DB::table('dentist_branch_assignments as a')->join('dentists as d', 'd.id', '=', 'a.dentist_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.dentist_id' => $row->dentist_id,
                'a.status' => 'active', 'd.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active',
                'e.clinic_id' => $branch->clinic_id, 'e.status' => 'active'])
            ->where('a.starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $date))->exists();
        if (! $assigned) {
            throw ValidationException::withMessages(['dentist_id' => __('The dentist must be active and assigned to this branch.')]);
        }
        if ($row->examination_id !== null && ! Examination::forBranch($branch->clinic_id, $branch->id)
            ->where('patient_id', $row->patient_id)->whereKey($row->examination_id)->exists()) {
            throw ValidationException::withMessages(['examination_id' => __('Select an examination of this patient at this branch.')]);
        }
        if (! $this->usableCodes()->contains('code', $row->diagnosis_code)) {
            throw ValidationException::withMessages(['diagnosis_code' => __('Select an active, reviewed diagnosis code.')]);
        }
        if ($row->authored_locale_code !== null && ! DB::table('locales')->where(['code' => $row->authored_locale_code, 'is_active' => true])->exists()) {
            throw ValidationException::withMessages(['authored_locale_code' => __('Select an active language.')]);
        }
        if (Diagnosis::where(['clinic_id' => $row->clinic_id, 'patient_id' => $row->patient_id, 'diagnosis_code' => $row->diagnosis_code])
            ->whereIn('status', [DiagnosisStatus::Provisional->value, DiagnosisStatus::Confirmed->value])
            ->where(fn ($q) => $row->tooth_id === null ? $q->whereNull('tooth_id') : $q->where('tooth_id', $row->tooth_id))->exists()) {
            throw ValidationException::withMessages(['diagnosis_code' => __('This diagnosis is already open for this patient and tooth.')]);
        }
    }
}
