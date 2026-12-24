<?php

namespace App\Services\Examinations;

use App\Enums\ExaminationStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationNoteVersion;
use App\Models\Users\User;
use App\Policies\ExaminationPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ExaminationService
{
    public function __construct(
        private readonly ExaminationPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<Examination> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return Examination::forBranch($branch->clinic_id, $branch->id)
            ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    public function detail(User $actor, ClinicBranch $branch, int $id): Examination
    {
        $row = $this->visible($actor, $branch)->findOrFail($id);
        $row->setRelation('versions', $row->versions()->where('clinic_id', $branch->clinic_id)->get());

        return $row;
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, array $data): Examination
    {
        return $this->write($actor, $branch, 'create', null, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $id, array $data): Examination
    {
        return $this->write($actor, $branch, 'update', $id, $data);
    }

    public function sign(User $actor, ClinicBranch $branch, int $id): Examination
    {
        return $this->write($actor, $branch, 'sign', $id, []);
    }

    /** @param array<string, mixed> $data */
    public function amend(User $actor, ClinicBranch $branch, int $id, array $data): Examination
    {
        return $this->write($actor, $branch, 'amend', $id, $data);
    }

    /**
     * @param  'create'|'update'|'sign'|'amend'  $action
     * @param  array<string, mixed>  $data  Validated by ExaminationRequest.
     */
    private function write(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): Examination
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $this->policy->authorize($actor, $branch, $action);
                $row = $id === null ? new Examination : $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
                $patient = $this->patients->clinicalPatients($branch)->lockForUpdate()
                    ->findOrFail($id === null ? (int) $data['patient_id'] : $row->patient_id);
                if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['patient_id' => __('This patient record is closed for editing.')]);
                }

                $previous = $id === null ? null : $row->status->value;
                if ($id === null) {
                    $row->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient->id,
                        'created_by' => $actor->id, 'status' => ExaminationStatus::Draft]);
                }
                if (in_array($action, ['create', 'update'], true)) {
                    if ($row->status !== ExaminationStatus::Draft) {
                        throw ValidationException::withMessages(['status' => __('Only drafts can be edited.')]);
                    }
                    $row->fill(array_intersect_key($data, array_flip(['dentist_id', 'appointment_id', 'examined_at', 'authored_locale_code', 'chief_complaint', 'clinical_notes'])));
                } else {
                    $target = $action === 'sign' ? ExaminationStatus::Signed : ExaminationStatus::Amended;
                    abort_unless($this->policy->isExaminer($actor, $branch, $row->dentist_id), 403);
                    if (! $row->status->canBecome($target)) {
                        throw ValidationException::withMessages(['status' => __('Invalid examination transition.')]);
                    }
                    if ($action === 'sign') {
                        $row->signed_at = Carbon::now('UTC');
                        $row->signed_by = $actor->id;
                    } else {
                        abort_unless((int) $row->signed_by === $actor->id, 403);
                        $row->fill(['chief_complaint' => $data['chief_complaint'], 'clinical_notes' => $data['clinical_notes']]);
                        if (! $row->isDirty(['chief_complaint', 'clinical_notes'])) {
                            throw ValidationException::withMessages(['clinical_notes' => __('An amendment must change the notes or complaint.')]);
                        }
                    }
                    $row->status = $target;
                }
                $this->validateLinks($branch, $row);
                $fields = array_keys($row->getDirty());
                if (! $fields) {
                    return $row;
                }
                throw_unless($row->save(), new RuntimeException('Examination save failed.'));
                if ($row->status->isSigned()) {
                    $this->snapshot($row, $actor);
                }
                $event = match ($action) {
                    'create' => 'created','update' => 'updated','sign' => 'signed','amend' => 'amended'
                };
                $auditId = $this->audit->record('examination.'.$event, 'examination', $row->id, $actor, clinicId: $branch->clinic_id);
                $changes = ['status' => [$previous, $row->status->value]];
                foreach (['branch_id', 'patient_id', 'dentist_id', 'appointment_id'] as $field) {
                    $changes[$field] = [null, (string) ($row->$field ?? 'none')];
                }
                foreach (array_diff($fields, array_keys($changes)) as $field) {
                    $changes[$field] = [null, 'changed'];
                }
                $this->audit->recordChanges($auditId, $changes);

                return $row;
            }, 3);
        } catch (QueryException $error) {
            // A SQL exception can contain bound clinical values. Never propagate its message or chain.
            if (str_contains($error->getMessage(), 'UNIQUE constraint failed: examinations.clinic_id, examinations.appointment_id')) {
                throw ValidationException::withMessages(['appointment_id' => __('This appointment already has an examination.')]);
            }
            throw new RuntimeException('Examination transaction failed.');
        }
    }

    private function validateLinks(ClinicBranch $branch, Examination $row): void
    {
        if ($row->examined_at->isFuture()) {
            throw ValidationException::withMessages(['examined_at' => __('The examination cannot be in the future.')]);
        }
        $date = $row->examined_at->copy()->setTimezone($branch->time_zone ?: 'UTC')->toDateString();
        $assigned = DB::table('dentist_branch_assignments as a')->join('dentists as d', 'd.id', '=', 'a.dentist_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['a.clinic_id' => $branch->clinic_id, 'a.branch_id' => $branch->id, 'a.dentist_id' => $row->dentist_id,
                'a.status' => 'active', 'd.clinic_id' => $branch->clinic_id, 'd.professional_status' => 'active',
                'e.clinic_id' => $branch->clinic_id, 'e.status' => 'active'])
            ->where('a.starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $date))->exists();
        if (! $assigned) {
            throw ValidationException::withMessages(['dentist_id' => __('The dentist must be active and assigned to this branch on that date.')]);
        }
        if ($row->authored_locale_code !== null && ! DB::table('locales')->where(['code' => $row->authored_locale_code, 'is_active' => true])->exists()) {
            throw ValidationException::withMessages(['authored_locale_code' => __('Select an active language.')]);
        }
        if ($row->appointment_id === null) {
            return;
        }
        $valid = DB::table('appointments')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id,
            'patient_id' => $row->patient_id, 'id' => $row->appointment_id])->whereNull('deleted_at')
            ->whereIn('status', ['arrived', 'in_treatment', 'completed'])->lockForUpdate()->first(['id']);
        if (! $valid) {
            throw ValidationException::withMessages(['appointment_id' => __('Select an eligible appointment for this patient.')]);
        }
        if (Examination::forBranch($branch->clinic_id, $branch->id)->where('appointment_id', $row->appointment_id)
            ->when($row->exists, fn ($query) => $query->whereKeyNot($row->id))->exists()) {
            throw ValidationException::withMessages(['appointment_id' => __('This appointment already has an examination.')]);
        }
    }

    private function snapshot(Examination $row, User $actor): void
    {
        $number = (int) $row->versions()->where('clinic_id', $row->clinic_id)->max('version_no') + 1;
        $version = new ExaminationNoteVersion;
        $version->forceFill($row->only(['clinic_id', 'status', 'dentist_id', 'chief_complaint', 'clinical_notes', 'examined_at', 'authored_locale_code'])
            + ['examination_id' => $row->id, 'version_no' => $number, 'saved_by' => $actor->id, 'saved_at' => now()->utc()]);
        throw_unless($version->save(), new RuntimeException('Examination version save failed.'));
    }
}
