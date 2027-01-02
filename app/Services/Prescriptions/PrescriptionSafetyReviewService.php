<?php

namespace App\Services\Prescriptions;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Enums\PrescriptionReviewStatus as Status;
use App\Enums\PrescriptionStatus;
use App\Enums\PrescriptionWarningType as Warning;
use App\Models\Branches\ClinicBranch;
use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionSafetyReview as Review;
use App\Models\Users\User;
use App\Policies\PrescriptionSafetyReviewPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientAccessJournal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class PrescriptionSafetyReviewService
{
    public function __construct(
        private readonly PrescriptionSafetyReviewPolicy $policy,
        private readonly PrescriptionService $prescriptions,
        private readonly PrescriptionSafety $safety,
        private readonly PatientAccessJournal $journal,
        private readonly AuditTrail $audit,
    ) {}

    /** @return array<string, mixed> */
    public function listing(User $actor, ClinicBranch $branch, int $prescription): array
    {
        abort_unless($this->policy->grants($actor, $branch)['view'], 403);

        return DB::transaction(function () use ($actor, $branch, $prescription): array {
            $row = $this->prescriptions->visible($actor, $branch)->findOrFail($prescription);
            try {
                $this->journal->record($branch->clinic_id, $branch->id, $row->patient_id, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);
            } catch (Throwable) {
                abort(503);
            }
            $context = $this->safety->snapshot($row);
            $reviews = $this->history($row);

            return [
                'version' => $this->version($context['fingerprint'], $reviews),
                'status' => $row->status->value, 'can' => $this->policy->actions($actor, $branch, $row),
                'items' => $context['items'],
                'catalog' => app(\App\Policies\PrescriptionPolicy::class)->abilities($actor, $branch)['medicines']
                    ? $context['catalog'] : [],
                'allergies' => array_map(static fn ($a) => Arr::only((array) $a,
                    ['id', 'substance_name', 'reaction', 'severity', 'status', 'reviewed_at']), $context['allergies']),
                'medications' => array_map(static fn ($m) => Arr::only((array) $m,
                    ['medication_name', 'dose_text', 'frequency_text', 'status', 'started_on', 'ended_on']), $context['medications']),
                'reviews' => $reviews->map(static fn (Review $review) => $review->only([
                    'id', 'warning_type', 'patient_allergy_id', 'finding_text', 'review_status', 'decision_reason', 'reviewed_by', 'reviewed_at',
                ])),
            ];
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function save(User $actor, ClinicBranch $branch, int $prescription, string $action, ?int $id, array $data): int
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $prescription, $action, $id, $data): int {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                abort_unless($this->policy->grants($actor, $branch)[$action] ?? false, 403);
                $row = $this->prescriptions->visible($actor, $branch)->lockForUpdate()->findOrFail($prescription);
                if ($row->status !== PrescriptionStatus::Draft) {
                    throw ValidationException::withMessages(['status' => __('This action is unavailable in the current state.')]);
                }
                abort_unless($this->policy->actions($actor, $branch, $row)[$action] ?? false, 403);
                $reviews = $this->history($row);
                $context = $this->safety->snapshot($row);
                if (! hash_equals($this->version($context['fingerprint'], $reviews), $data['version'] ?? '')) {
                    throw ValidationException::withMessages(['version' => __('This prescription changed. Reopen it and try again.')]);
                }

                $status = match ($action) {
                    'create' => Status::Pending,
                    'resolve' => Status::Resolved,
                    'override' => Status::Overridden,
                    'complete' => Status::Completed,
                    default => abort(403),
                };
                if ($status === Status::Resolved || $status === Status::Overridden) {
                    $review = $reviews->find($id) ?? abort(404);
                    if ($review->review_status !== Status::Pending || blank($data['decision_reason'] ?? null)) {
                        throw ValidationException::withMessages(['review' => __('Check the safety review fields.')]);
                    }
                    $review->decision_reason = $data['decision_reason'];
                } else {
                    $overall = $status === Status::Completed;
                    if ($overall) {
                        if (empty($data['confirmed']) || $reviews->contains('review_status', Status::Pending)) {
                            throw ValidationException::withMessages(['review' => __('Review all sections and address every pending warning first.')]);
                        }
                        $this->safety->validateItems($context['items']);
                    }
                    $type = $overall ? Warning::Overall : Warning::from($data['warning_type']);
                    $allergy = $data['patient_allergy_id'] ?? null;
                    if ($type === Warning::Allergy ? ! in_array((int) $allergy, array_column($context['allergies'], 'id'), true) : $allergy !== null) {
                        throw ValidationException::withMessages(['patient_allergy_id' => __('Select an allergy for this patient.')]);
                    }
                    $review = new Review;
                    $review->forceFill(['clinic_id' => $branch->clinic_id, 'prescription_id' => $row->id,
                        'warning_type' => $type, 'patient_allergy_id' => $allergy, 'finding_text' => $data['finding_text']]);
                }

                // Reassess even older pending warnings against the snapshot the reviewer just saw.
                $review->context_fingerprint = $context['fingerprint'];
                $review->review_status = $status;
                if ($status !== Status::Pending) {
                    $review->reviewed_by = $actor->id;
                    $review->reviewed_at = now()->utc()->toDateTimeString();
                }
                if (! $review->save()) {
                    throw new RuntimeException('Safety review save failed.');
                }
                $event = $status === Status::Pending ? 'created' : $status->value;
                $this->audit->record('prescription_safety_review.'.$event, 'prescription_safety_review', $review->getKey(), $actor, clinicId: $branch->clinic_id);

                return $review->getKey();
            }, 3);
        } catch (QueryException) {
            // Never report bindings or retain the database exception as the cause.
            throw new RuntimeException('Safety review transaction failed.');
        }
    }

    /** @return Collection<int, Review> */
    private function history(Prescription $row): Collection
    {
        return Review::where(['clinic_id' => $row->clinic_id, 'prescription_id' => $row->id])->orderBy('id')->sharedLock()->get();
    }

    /** @param Collection<int, Review> $reviews */
    private function version(string $fingerprint, Collection $reviews): string
    {
        $states = $reviews->map(static fn (Review $review) => [$review->id, $review->review_status->value]);

        return hash_hmac('sha256', json_encode([$fingerprint, $states], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
