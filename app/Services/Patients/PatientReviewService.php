<?php

namespace App\Services\Patients;

use App\Enums\PatientReviewStatus as Status;
use App\Http\Requests\Patients\PatientReviewRequest;
use App\Models\Patients\PatientReview;
use App\Models\Users\User;
use App\Policies\Patients\PatientReviewPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PatientReviewService
{
    public function __construct(
        private PatientReviewPolicy $policy,
        private PatientConsentService $consents,
        private VerifiedPatientPortalIdentity $portal,
        private AuditTrail $audit,
    ) {}

    /** @return Builder<PatientReview> */
    private function scoped(int $clinic, int $branch, ?int $patient): Builder
    {
        $query = PatientReview::where('clinic_id', $clinic)->where('branch_id', $branch);

        return $patient === null ? $query : $query->withTrashed()->where('patient_id', $patient);
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function listing(User $actor, int $clinic, int $branch, ?int $patient, array $filters): array
    {
        $abilities = $this->policy->authorize($actor, $clinic, $branch, $patient, 'view');
        $query = $this->scoped($clinic, $branch, $patient)
            ->select(['id', 'rating', 'moderation_status', 'authored_locale_code', 'created_at', 'published_at', 'deleted_at']);
        foreach (['q' => 'id', 'rating' => 'rating', 'locale' => 'authored_locale_code', 'status' => 'moderation_status'] as $key => $field) {
            if (isset($filters[$key])) {
                $query->where($field, $filters[$key]);
            }
        }
        if (isset($filters['date'])) {
            $query->whereDate('created_at', $filters['date']);
        }
        $order = $filters['order'] ?? 'desc';

        return [
            'reviews' => $query->orderBy('created_at', $order)->orderBy('id', $order)->paginate(10)->appends($filters),
            'abilities' => $abilities,
            'filters' => $filters,
            'locales' => DB::table('locales')->where('is_active', true)->orderBy('code')->pluck('code'),
            'consents' => $patient !== null && ($abilities['create'] || $abilities['update'])
                ? $this->eligible($clinic, $patient) : [],
        ];
    }

    /** @return list<int> */
    private function eligible(int $clinic, int $patient, ?int $id = null): array
    {
        $query = DB::table('patient_consents')->where('clinic_id', $clinic)->where('patient_id', $patient)
            ->where('consent_status', 'given')->where('given_at', '<=', now()->utc())->whereNull('withdrawn_at')
            ->where('lawful_basis', 'consent')->where('is_guardian', false)->where('signer_relationship', 'self');
        if ($id !== null) {
            $query->where('id', $id)->lockForUpdate();
        }

        return array_values($query->pluck('template_version_id', 'id')
            ->filter(fn ($version) => $this->consents->validReviewVersion($clinic, (int) $version))->keys()->all());
    }

    private function checkConsent(int $clinic, int $patient, int $id): void
    {
        if (! $id || ! $this->eligible($clinic, $patient, $id)) {
            throw ValidationException::withMessages(['consent_id' => __('A valid review consent is required.')]);
        }
    }

    private function revision(PatientReview $row): string
    {
        // Bind the decision to the exact ciphertext, scope and workflow state.
        $lastEvent = DB::table('audit_logs')->where('clinic_id', $row->clinic_id)->where('entity_type', 'patient_review')
            ->where('entity_id', (string) $row->id)->max('id');

        return hash_hmac('sha256', json_encode([$lastEvent, $row->getRawOriginal()], JSON_THROW_ON_ERROR), app('encrypter')->getKey());
    }

    private function independent(User $actor, PatientReview $row): void
    {
        abort_if($this->portal->reviewGrants($actor, $row->clinic_id, $row->patient_id, $row->branch_id)
            || DB::table('audit_logs')->where('clinic_id', $row->clinic_id)->where('entity_type', 'patient_review')
                ->where('entity_id', (string) $row->id)->where('actor_id', $actor->id)
                ->whereIn('action', ['patient_review.create', 'patient_review.update'])->exists()
            || DB::table('patient_consents')->where('clinic_id', $row->clinic_id)->where('patient_id', $row->patient_id)
                ->where('id', $row->consent_id)->where('captured_by', $actor->id)->exists(), 403);
    }

    /** @return array<string,mixed> */
    public function detail(User $actor, int $clinic, int $branch, ?int $patient, int $id): array
    {
        $this->policy->authorize($actor, $clinic, $branch, $patient, 'view');
        $row = $this->scoped($clinic, $branch, $patient)->findOrFail($id);
        if ($patient === null) {
            $this->independent($actor, $row);
            $this->checkConsent($clinic, $row->patient_id, $row->consent_id);
        }

        return [
            ...$row->only(['id', 'rating', 'authored_locale_code', 'moderation_status', 'deleted_at']),
            'consent_id' => $patient === null ? null : $row->consent_id,
            'review_text' => $row->trashed() ? null : $row->review_text,
            'revision' => $this->revision($row),
        ];
    }

    public function change(PatientReviewRequest $request, int $clinic, int $branch, ?int $patient, ?int $id): void
    {
        $actor = $request->user();
        $action = $request->operation();
        $data = $request->validated();
        DB::transaction(function () use ($actor, $clinic, $branch, $patient, $id, $action, $data): void {
            $this->policy->authorize($actor, $clinic, $branch, $patient, $action);
            if ($action === 'create') {
                $row = new PatientReview;
                $row->forceFill(['clinic_id' => $clinic, 'branch_id' => $branch, 'patient_id' => $patient]);
            } else {
                $row = $this->scoped($clinic, $branch, $patient)->lockForUpdate()->findOrFail($id);
                abort_unless(hash_equals($this->revision($row), $data['revision']), 409);
                abort_unless($row->trashed() === ($action === 'restore'), 409);
            }
            $status = Status::Pending;
            if ($patient === null) {
                $this->independent($actor, $row);
                abort_unless($row->moderation_status === ($action === 'unpublish' ? Status::Published : Status::Pending), 409);
                $status = match ($action) {
                    'publish' => Status::Published, 'reject' => Status::Rejected, 'unpublish' => Status::Pending,
                    default => abort(403),
                };
            } elseif (in_array($action, ['create', 'update'], true)) {
                $locale = $data['authored_locale_code'] ?? null;
                if ($locale !== null && ! DB::table('locales')->where('code', $locale)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['authored_locale_code' => __('Choose an active language.')]);
                }
                $row->forceFill(['rating' => (int) $data['rating'], 'authored_locale_code' => $locale,
                    'review_text' => $data['review_text'], 'consent_id' => (int) $data['consent_id']]);
            }
            if (! in_array($action, ['delete', 'unpublish'], true)) {
                $this->checkConsent($clinic, $row->patient_id, $row->consent_id);
            }
            $row->forceFill(['moderation_status' => $status,
                'published_at' => $status === Status::Published ? now()->utc() : null,
                'deleted_at' => $action === 'delete' ? now()->utc() : null]);
            if (! $row->save()) {
                throw new \RuntimeException('Review write failed.');
            }
            $this->audit->record('patient_review.'.$action, 'patient_review', $row->id, $actor,
                clinicId: $clinic, scope: 'clinic');
        }, 3);
    }
}
