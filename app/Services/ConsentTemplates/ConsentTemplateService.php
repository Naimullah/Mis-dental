<?php

namespace App\Services\ConsentTemplates;

use App\Http\Requests\ConsentTemplates\ConsentTemplateRequest;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ConsentTemplateService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $input */
    public function save(User $actor, int $clinicId, ?int $id, array $input): ConsentTemplate
    {
        return DB::transaction(function () use ($actor, $clinicId, $id, $input) {
            Gate::forUser($actor)->authorize($id === null ? 'create' : 'update', [ConsentTemplate::class, $clinicId]);
            $row = $id === null ? new ConsentTemplate : ConsentTemplate::forClinic($clinicId)->lockForUpdate()->findOrFail($id);
            $data = Validator::make(ConsentTemplateRequest::normalize($input),
                ConsentTemplateRequest::constraints($clinicId, $id === null))->validate();
            $row->clinic_id = $clinicId;
            $row->fill($data);
            if (! $row->isDirty()) {
                return $row;
            }
            try {
                if (! $row->save()) {
                    throw new RuntimeException('Consent template save failed.');
                }
            } catch (QueryException $error) {
                if (str_contains($error->getMessage(), 'Consent template identity already exists')
                    || str_contains($error->getMessage(), 'UNIQUE constraint failed: consent_templates.clinic_id, consent_templates.consent_code')) {
                    throw ValidationException::withMessages(['consent_code' => __('This code is already reserved.')]);
                }
                throw $error;
            }
            $this->record($actor, $row, $id === null ? 'created' : 'updated');

            return $row;
        });
    }

    public function archive(User $actor, int $clinicId, int $id): void
    {
        DB::transaction(function () use ($actor, $clinicId, $id): void {
            Gate::forUser($actor)->authorize('delete', [ConsentTemplate::class, $clinicId]);
            $row = ConsentTemplate::forClinic($clinicId)->lockForUpdate()->findOrFail($id);
            if ($row->is_active || in_array($row->consent_code, config('consent-templates.protected_codes'), true)) {
                throw ValidationException::withMessages(['template' => __('Active or protected templates cannot be archived.')]);
            }
            $versions = 'consent_template_versions';
            if (Schema::hasTable($versions) && (! Schema::hasColumns($versions, ['clinic_id', 'template_id'])
                || DB::table($versions)->where('clinic_id', $clinicId)->where('template_id', $id)->exists())) {
                throw ValidationException::withMessages(['template' => __('This template may still be in use.')]);
            }
            if (! $row->delete()) {
                throw new RuntimeException('Consent template archive failed.');
            }
            $this->record($actor, $row, 'archived');
        });
    }

    public function restore(User $actor, int $clinicId, int $id): void
    {
        DB::transaction(function () use ($actor, $clinicId, $id): void {
            Gate::forUser($actor)->authorize('restore', [ConsentTemplate::class, $clinicId]);
            $row = ConsentTemplate::forClinic($clinicId)->onlyTrashed()->lockForUpdate()->findOrFail($id);
            if ($row->is_active || ConsentTemplate::forClinic($clinicId)->withTrashed()
                ->where('consent_code', $row->consent_code)->whereKeyNot($id)->exists()) {
                throw ValidationException::withMessages(['template' => __('This template cannot be restored.')]);
            }
            if (! $row->restore()) {
                throw new RuntimeException('Consent template restore failed.');
            }
            $this->record($actor, $row, 'restored');
        });
    }

    private function record(User $actor, ConsentTemplate $row, string $action): void
    {
        $this->audit->record('consent_template.'.$action, 'consent_template', $row->getKey(), $actor, clinicId: $row->clinic_id);
    }
}
