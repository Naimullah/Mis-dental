<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientDuplicateReview;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientDuplicateReviewPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

final class PatientDuplicateReviewService
{
    public function __construct(
        private readonly PatientDuplicateReviewPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /** Require current branch visibility of both patients, even when following an old review link. */
    private function rows(ClinicBranch $branch, int $patient): Builder
    {
        $visible = $this->patients->clinicalPatients($branch)->select('patients.id');

        return DB::table('patient_duplicate_reviews')->where('clinic_id', $branch->clinic_id)
            ->where(fn ($query) => $query->where('candidate_patient_id', $patient)->orWhere('matched_patient_id', $patient))
            ->whereIn('candidate_patient_id', clone $visible)->whereIn('matched_patient_id', $visible);
    }

    /** @return Collection<int, stdClass> */
    public function summaries(User $actor, ClinicBranch $branch, int $patient): Collection
    {
        abort_unless($this->policy->view($actor, $branch), 403);
        $summaries = $this->rows($branch, $patient)
            ->select(['id', 'clinic_id', 'result', 'reviewed_at'])
            ->selectRaw('CASE WHEN candidate_patient_id = ? THEN matched_patient_id ELSE candidate_patient_id END AS other_id', [$patient]);

        return DB::query()->fromSub($summaries, 'reviews')
            ->join('patients as other_patient', function (JoinClause $join): void {
                $join->on('other_patient.clinic_id', '=', 'reviews.clinic_id')
                    ->on('other_patient.id', '=', 'reviews.other_id');
            })
            ->orderByRaw('CASE WHEN reviews.result IS NULL THEN 0 ELSE 1 END')->orderByDesc('reviews.id')
            ->get(['reviews.id', 'reviews.other_id', 'other_patient.patient_no', 'reviews.result', 'reviews.reviewed_at']);
    }

    public function notes(User $actor, ClinicBranch $branch, int $patient, int $record): ?string
    {
        abort_unless($this->policy->view($actor, $branch), 403);

        return $this->rows($branch, $patient)->where('id', $record)->whereNotNull('result')->firstOrFail(['notes'])->notes;
    }

    public function open(User $actor, ClinicBranch $branch, int $patient, string $number): void
    {
        try {
            DB::transaction(function () use ($actor, $branch, $patient, $number): void {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                abort_unless($this->policy->create($actor, $branch), 403);
                $visible = $this->patients->clinicalPatients($branch);
                $current = (clone $visible)->lockForUpdate()->findOrFail($patient);
                if (in_array($current->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
                }
                $other = $visible->where('patient_no', $number)->whereKeyNot($patient)->value('patients.id');
                if (! $other || $this->rows($branch, $patient)->whereNull('result')
                    ->where(fn ($query) => $query->where('candidate_patient_id', $other)->orWhere('matched_patient_id', $other))->exists()) {
                    $this->invalidPair();
                }

                $id = PatientDuplicateReview::query()->insertGetId([
                    'clinic_id' => $branch->clinic_id, 'candidate_patient_id' => $patient, 'matched_patient_id' => $other,
                ]);
                $this->record($actor, $branch, $patient, $id, 'opened');
            }, 3);
        } catch (QueryException $error) {
            if (in_array((string) $error->getCode(), ['23000', '23505'], true) && str_contains($error->getSql(), 'patient_duplicate_reviews')) {
                $this->invalidPair();
            }
            throw new RuntimeException('Patient review write failed.');
        }
    }

    public function decide(User $actor, ClinicBranch $branch, int $patient, int $record, string $result, #[\SensitiveParameter] ?string $notes): void
    {
        try {
            DB::transaction(function () use ($actor, $branch, $patient, $record, $result, $notes): void {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                abort_unless($this->policy->update($actor, $branch), 403);
                $pending = $this->rows($branch, $patient)->where('id', $record)->whereNull('result');
                (clone $pending)->lockForUpdate()->firstOrFail(['id']);
                $changed = $pending->update([
                    'result' => $result, 'reviewed_by' => $actor->id, 'reviewed_at' => now()->utc(), 'notes' => $notes,
                ]);
                abort_unless($changed === 1, 404);
                $this->record($actor, $branch, $patient, $record, 'decided');
            }, 3);
        } catch (QueryException) {
            // Query exceptions can carry the full notes in their SQL bindings.
            throw new RuntimeException('Patient review decision failed.');
        }
    }

    private function record(User $actor, ClinicBranch $branch, int $patient, int $id, string $action): void
    {
        $event = $this->audit->record('patient_duplicate_review.'.$action, 'patient_duplicate_review', $id, $actor, clinicId: $branch->clinic_id);
        $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'patient_id' => [null, (string) $patient]]);
    }

    private function invalidPair(): never
    {
        throw ValidationException::withMessages(['patient_no' => __('Check the patient record and selected details.')]);
    }
}
