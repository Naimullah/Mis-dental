<?php

namespace App\Services\Patients;

use App\Http\Requests\Patients\PatientConsentRequest;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Patients\PatientConsent;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class PatientConsentService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return Builder<PatientConsent> */
    private function rows(int $clinic, int $patient): Builder
    {
        // Never load evidence references, including during writes and error handling.
        return PatientConsent::forClinic($clinic)->where('patient_id', $patient)
            ->select(['id', 'clinic_id', 'patient_id', 'template_version_id', 'captured_by', 'consent_status',
                'lawful_basis', 'signer_name', 'signer_relationship', 'is_guardian', 'given_at', 'withdrawn_at']);
    }

    /** @return Builder<PatientConsent> */
    public function visible(User $actor, int $clinic, int $patient): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', [PatientConsent::class, $clinic, $patient]);

        return $this->rows($clinic, $patient)->with(['templateVersion' => fn ($query) => $query
            ->where('clinic_id', $clinic)->select(['id', 'template_id', 'version_code', 'locale_code'])
            ->with(['template' => fn ($template) => $template->where('clinic_id', $clinic)->select(['id', 'consent_code'])])]);
    }

    /** @return array<string,mixed> */
    public function wording(User $actor, int $clinic, int $patient, int $id): array
    {
        Gate::forUser($actor)->authorize('viewAny', [PatientConsent::class, $clinic, $patient]);
        $row = $this->rows($clinic, $patient)->findOrFail($id);
        $version = ConsentTemplateVersion::forClinic($clinic)->findOrFail($row->template_version_id);
        $result = ['text' => $this->verifiedText($version), 'locale_code' => $version->locale_code,
            'version_code' => $version->version_code, 'signer_name' => $row->signer_name,
            'signer_relationship' => $row->signer_relationship, 'is_guardian' => $row->is_guardian];
        if ($row->consent_status === 'draft' && $row->captured_by === $actor->id
            && $actor->can('update', [PatientConsent::class, $clinic, $patient])
            && $actor->can('signAs', [PatientConsent::class, $clinic, $patient, $row->signer_relationship, $row->is_guardian])
            && ! str_starts_with($result['text'], 'SYNTHETIC PLACEHOLDER - NOT LEGAL WORDING')
            && $this->effectiveVersions($clinic)->whereKey($version->id)->exists()) {
            $result['confirmation'] = $this->confirmation($row, $version);
        }

        return $result;
    }

    /** @param array<string,mixed> $input */
    public function change(User $actor, int $clinic, int $patient, string $operation, ?int $id, array $input): void
    {
        DB::transaction(function () use ($actor, $clinic, $patient, $operation, $id, $input): void {
            $gate = Gate::forUser($actor);
            $context = [PatientConsent::class, $clinic, $patient];
            $gate->authorize(PatientConsentRequest::ability($operation), $context);
            $data = Validator::make(PatientConsentRequest::normalize($input), PatientConsentRequest::constraints($operation))->validate();
            if ($operation === 'create') {
                $version = $this->currentVersion($clinic, (int) $data['template_version_id']);
                $row = new PatientConsent;
                $row->forceFill(['clinic_id' => $clinic, 'patient_id' => $patient, 'template_version_id' => $version->id,
                    'captured_by' => $actor->id, 'consent_status' => 'draft', 'lawful_basis' => 'consent']);
            } else {
                $row = $this->rows($clinic, $patient)->lockForUpdate()->findOrFail($id);
                $allowed = match ($operation) {
                    'edit', 'give' => ['draft'],
                    'withdraw' => ['given'],
                    'void' => ['draft', 'given'],
                    default => abort(403),
                };
                if (! in_array($row->consent_status, $allowed, true)) {
                    throw ValidationException::withMessages(['consent' => __('This consent can no longer be changed in that way.')]);
                }
                if (in_array($operation, ['edit', 'give'], true)) {
                    abort_unless($row->captured_by === $actor->id, 403);
                }
            }

            if (in_array($operation, ['create', 'edit'], true)) {
                $gate->authorize('signAs', [...$context, $data['signer_relationship'], (bool) $data['is_guardian']]);
                $row->forceFill(['signer_name' => $data['signer_name'], 'signer_relationship' => $data['signer_relationship'],
                    'is_guardian' => (bool) $data['is_guardian']]);
            } elseif ($operation === 'give') {
                $gate->authorize('signAs', [...$context, $row->signer_relationship, $row->is_guardian]);
                $version = $this->currentVersion($clinic, $row->template_version_id);
                if (! hash_equals($this->confirmation($row, $version), $data['confirmation'])
                    || str_starts_with($this->verifiedText($version), 'SYNTHETIC PLACEHOLDER - NOT LEGAL WORDING')) {
                    throw ValidationException::withMessages(['confirmation' => __('Review the current consent wording before signing.')]);
                }
                $row->forceFill(['consent_status' => 'given', 'given_at' => now()->utc()]);
            } elseif ($operation === 'withdraw') {
                $row->forceFill(['consent_status' => 'withdrawn', 'withdrawn_at' => now()->utc()]);
            } else {
                $row->forceFill(['consent_status' => 'voided']);
            }

            if (! $row->isDirty()) {
                return;
            }
            if (! $row->save()) {
                throw new RuntimeException('Patient consent save failed.');
            }
            if (in_array($operation, ['withdraw', 'void'], true) && DB::getSchemaBuilder()->hasTable('patient_reviews')) {
                // Revocation covers every publication dependent on this exact consent.
                $published = DB::table('patient_reviews')->where('clinic_id', $clinic)->where('patient_id', $patient)
                    ->where('consent_id', $row->id)->where('moderation_status', 'published')->lockForUpdate();
                foreach ($published->pluck('id') as $reviewId) {
                    (clone $published)->where('id', $reviewId)->update(['moderation_status' => 'pending', 'published_at' => null]);
                    $this->audit->record('patient_review.consent_revoked', 'patient_review', $reviewId, $actor,
                        clinicId: $clinic, scope: 'clinic');
                }
            }
            $event = match ($operation) {
                'create' => 'created', 'edit' => 'updated', 'give' => 'given',
                'withdraw' => 'withdrawn', 'void' => 'voided',
            };
            $log = $this->audit->record('patient_consent.'.$event, 'patient_consent', $row->getKey(), $actor,
                clinicId: $clinic, scope: 'clinic');
            if ($operation === 'void') {
                $this->audit->recordChanges($log, ['void_reason' => [null, $data['reason']]]);
            }
        });
    }

    private function currentVersion(int $clinic, int $id): ConsentTemplateVersion
    {
        return $this->effectiveVersions($clinic)->lockForUpdate()->findOrFail($id);
    }

    /** @return Builder<ConsentTemplateVersion> */
    public function choices(User $actor, int $clinic, int $patient): Builder
    {
        Gate::forUser($actor)->authorize('create', [PatientConsent::class, $clinic, $patient]);

        return $this->effectiveVersions($clinic)
            ->join('consent_templates as t', 't.id', '=', 'consent_template_versions.template_id')
            ->where('t.clinic_id', $clinic)
            ->select(['consent_template_versions.id', 't.consent_code', 'locale_code', 'version_code'])
            ->orderBy('t.consent_code')->orderBy('locale_code');
    }

    /** @return Builder<ConsentTemplateVersion> */
    private function effectiveVersions(int $clinic): Builder
    {
        $today = now()->utc()->toDateString();

        return ConsentTemplateVersion::forClinic($clinic)->where('effective_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $today))
            ->whereHas('template', fn ($query) => $query->where('clinic_id', $clinic)
                ->whereNull('deleted_at')->where('is_active', true));
    }

    public function validReviewVersion(int $clinic, int $versionId): bool
    {
        $versions = config("patient-reviews.versions.{$clinic}", []);
        if (! is_array($versions) || ! in_array($versionId, $versions, true)) {
            return false;
        }
        $version = $this->effectiveVersions($clinic)->find($versionId);
        if (! $version) {
            return false;
        }
        try {
            $text = $this->verifiedText($version);

            return trim($text) !== '' && ! str_starts_with($text, 'SYNTHETIC PLACEHOLDER - NOT LEGAL WORDING');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            return false;
        }
    }

    private function verifiedText(ConsentTemplateVersion $version): string
    {
        $key = ConsentTemplateVersion::storageKey($version->clinic_id, $version->template_id, $version->locale_code, $version->version_code);
        try {
            $text = $version->content_storage_key === $key ? Storage::disk('local')->get($key) : null;
        } catch (Throwable) {
            $text = null;
        }
        if (! is_string($text) || ! hash_equals($version->text_hash, hash('sha256', $text))) {
            abort(409, __('Consent wording could not be verified.'));
        }

        return $text;
    }

    private function confirmation(PatientConsent $row, ConsentTemplateVersion $version): string
    {
        return hash_hmac('sha256', json_encode([$row->id, $row->captured_by, $row->clinic_id, $row->patient_id,
            $row->signer_name, $row->signer_relationship, $row->is_guardian, $version->id, $version->locale_code,
            $version->text_hash], JSON_THROW_ON_ERROR), app('encrypter')->getKey());
    }
}
