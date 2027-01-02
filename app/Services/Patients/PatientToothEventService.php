<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientToothEvent;
use App\Models\Users\User;
use App\Policies\ExaminationPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientToothEventPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PatientToothEventService
{
    public function __construct(
        private readonly PatientToothEventPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly ExaminationPolicy $clinicians,
        private readonly AuditTrail $audit,
    ) {}

    /** @param array<string, mixed> $data */
    public function append(User $actor, ClinicBranch $branch, int $patient, array $data): int
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $patient, $data): int {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                abort_unless($this->policy->create($actor, $branch), 403);
                $person = $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($patient, ['patients.id', 'patients.status']);
                if (in_array($person->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $owner = ['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient];
                $exam = $data['examination_id'] ?? null;
                $procedure = $data['procedure_id'] ?? null;
                $tooth = $data['tooth_id'] ?? null;
                if (($exam === null) === ($procedure === null)) {
                    throw ValidationException::withMessages(['examination_id' => __('Choose one signed source.')]);
                }
                if ($exam !== null) {
                    $source = DB::table('examinations')->where($owner)->where('id', $exam)
                        ->whereIn('status', ['signed', 'amended'])->sharedLock()->first(['dentist_id', 'examined_at as occurred_at']);
                } else {
                    $source = DB::table('session_procedures as p')
                        ->join('treatment_sessions as s', fn ($join) => $join->on('s.clinic_id', '=', 'p.clinic_id')->on('s.id', '=', 'p.session_id'))
                        ->where(['p.clinic_id' => $branch->clinic_id, 'p.id' => $procedure, 'p.status' => 'signed',
                            's.branch_id' => $branch->id, 's.patient_id' => $patient])
                        ->sharedLock()->first(['s.dentist_id', 'p.performed_at as occurred_at']);
                }
                if (! $source) {
                    throw ValidationException::withMessages([$exam !== null ? 'examination_id' : 'procedure_id' => __('Choose one signed source.')]);
                }
                abort_unless($this->clinicians->isExaminer($actor, $branch, $source->dentist_id), 403);
                if ($tooth !== null) {
                    $valid = $procedure === null
                        ? DB::table('teeth')->where('id', $tooth)->exists()
                        : DB::table('procedure_teeth')->where(['clinic_id' => $branch->clinic_id, 'procedure_id' => $procedure, 'tooth_id' => $tooth])->exists();
                    if (! $valid) {
                        throw ValidationException::withMessages(['tooth_id' => __('Choose a tooth covered by the source.')]);
                    }
                }

                $code = $data['tooth_status_code'];
                $label = DB::table('tooth_status_codes')->where('code', $code)->where('is_active', true)
                    ->whereNull('deleted_at')->sharedLock()->value('english_name');
                if (! is_string($label) || (config('tooth-status-codes.reviewed_labels', [])[$code] ?? null) !== $label) {
                    throw ValidationException::withMessages(['tooth_status_code' => __('This code and label require clinical review.')]);
                }

                $id = PatientToothEvent::query()->insertGetId($owner + [
                    'event_type' => $exam !== null ? 'examination' : 'procedure',
                    'examination_id' => $exam, 'procedure_id' => $procedure, 'tooth_id' => $tooth,
                    'tooth_status_code' => $code, 'recorded_by' => $actor->id, 'occurred_at' => $source->occurred_at,
                ]);
                $event = $this->audit->record('patient_tooth_event.created', 'patient_tooth_event', $id, $actor, clinicId: $branch->clinic_id);
                $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'patient_id' => [null, (string) $patient]]);

                return $id;
            }, 3);
        } catch (QueryException) {
            // Database exception messages can contain patient data and clinical codes.
            throw new RuntimeException('Patient tooth event write failed.');
        }
    }
}
