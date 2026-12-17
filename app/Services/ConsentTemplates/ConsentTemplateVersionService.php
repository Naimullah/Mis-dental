<?php

namespace App\Services\ConsentTemplates;

use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Publishing and ending consent template versions. The legal wording is stored exactly as submitted (the request is
 * only trimmed by the framework) on the private disk under a key the server derives; its SHA-256 is stored with the
 * row. The wording, hash and key are never written to the audit record or returned to the browser.
 */
final class ConsentTemplateVersionService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return Builder<ConsentTemplateVersion> */
    public function visible(User $actor, int $clinicId, int $templateId): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', [ConsentTemplateVersion::class, $clinicId]);
        ConsentTemplate::forClinic($clinicId)->withTrashed()->findOrFail($templateId);

        return ConsentTemplateVersion::forClinic($clinicId)->where('template_id', $templateId);
    }

    /** @param array<string, mixed> $input Input validated by ConsentTemplateVersionRequest. */
    public function create(User $actor, int $clinicId, int $templateId, array $input): ConsentTemplateVersion
    {
        $written = null;
        try {
            return DB::transaction(function () use ($actor, $clinicId, $templateId, $input, &$written): ConsentTemplateVersion {
                Gate::forUser($actor)->authorize('create', [ConsentTemplateVersion::class, $clinicId]);
                $template = ConsentTemplate::forClinic($clinicId)->withTrashed()->lockForUpdate()->findOrFail($templateId);
                if ($template->trashed()) {
                    throw ValidationException::withMessages(['template' => __('An archived template cannot take new versions.')]);
                }

                $content = (string) $input['content'];
                $key = ConsentTemplateVersion::storageKey($clinicId, $templateId, (string) $input['locale_code'], (string) $input['version_code']);
                $version = new ConsentTemplateVersion;
                $version->forceFill([
                    'clinic_id' => $clinicId, 'template_id' => $templateId, 'locale_code' => $input['locale_code'],
                    'version_code' => $input['version_code'], 'text_hash' => hash('sha256', $content),
                    'content_storage_key' => $key, 'effective_from' => $input['effective_from'], 'created_by' => $actor->getKey(),
                ]);
                try {
                    if (! $version->save()) {
                        throw new RuntimeException('Consent template version save failed.');
                    }
                } catch (QueryException $error) {
                    throw $this->translate($error);
                }

                if (! Storage::disk('local')->put($key, $content)) {
                    throw new RuntimeException('Consent template version text could not be stored.');
                }
                $written = $key;

                $this->record($actor, $version, 'created', [
                    'template_id' => [null, (string) $templateId], 'locale_code' => [null, (string) $input['locale_code']],
                    'version_code' => [null, (string) $input['version_code']], 'effective_from' => [null, (string) $input['effective_from']],
                ]);

                return $version;
            }, 3);
        } catch (Throwable $failure) {
            if ($written !== null) {
                Storage::disk('local')->delete($written);
            }
            throw $failure;
        }
    }

    /** @param string $effectiveTo Validated Y-m-d date. */
    public function end(User $actor, int $clinicId, int $templateId, int $versionId, string $effectiveTo): ConsentTemplateVersion
    {
        return DB::transaction(function () use ($actor, $clinicId, $templateId, $versionId, $effectiveTo): ConsentTemplateVersion {
            Gate::forUser($actor)->authorize('update', [ConsentTemplateVersion::class, $clinicId]);
            $version = ConsentTemplateVersion::forClinic($clinicId)->where('template_id', $templateId)->lockForUpdate()->findOrFail($versionId);
            if ($version->effective_to !== null) {
                throw ValidationException::withMessages(['effective_to' => __('This version has already ended.')]);
            }
            $start = $version->effective_from;
            if ($effectiveTo < $start->format('Y-m-d')) {
                throw ValidationException::withMessages(['effective_to' => __('The end date cannot be before the start date.')]);
            }
            if ($effectiveTo < CarbonImmutable::now('UTC')->format('Y-m-d')) {
                throw ValidationException::withMessages(['effective_to' => __('A date in the past cannot be used.')]);
            }

            $version->setAttribute('effective_to', $effectiveTo);
            $version->setAttribute('updated_by', $actor->getKey());
            try {
                if (! $version->save()) {
                    throw new RuntimeException('Consent template version end failed.');
                }
            } catch (QueryException $error) {
                throw $this->translate($error);
            }
            $this->record($actor, $version, 'ended', ['effective_to' => [null, $effectiveTo]]);

            return $version;
        }, 3);
    }

    private function translate(QueryException $error): Throwable
    {
        $message = $error->getMessage();
        if (str_contains($message, 'period overlaps')) {
            return ValidationException::withMessages(['effective_from' => __('This period overlaps another version of the same template and language.')]);
        }
        if (str_contains($message, 'UNIQUE constraint failed')) {
            return ValidationException::withMessages(['version_code' => __('This version code is already used for this template and language.')]);
        }
        if (str_contains($message, 'archived')) {
            return ValidationException::withMessages(['template' => __('An archived template cannot take new versions.')]);
        }
        if (str_contains($message, 'past period')) {
            return ValidationException::withMessages(['effective_to' => __('A date in the past cannot be used.')]);
        }

        return $error;
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Non-sensitive fields only: never wording, hash or key. */
    private function record(User $actor, ConsentTemplateVersion $version, string $event, array $changes): void
    {
        $eventId = $this->audit->record('consent_template_version.'.$event, 'consent_template_version', $version->getKey(), $actor, clinicId: (int) $version->clinic_id);
        $this->audit->recordChanges($eventId, $changes);
    }
}
