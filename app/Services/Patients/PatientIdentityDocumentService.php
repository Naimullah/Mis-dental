<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\Patients\PatientIdentityDocument;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientIdentityDocumentPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PatientIdentityDocumentService
{
    public function __construct(
        private readonly PatientIdentityDocumentPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /** @return array<string, mixed> */
    public function profile(User $actor, ClinicBranch $branch, int $patient): array
    {
        abort_unless($this->policy->view($actor, $branch), 403);
        $visible = $this->patients->clinicalPatients($branch)->where('patients.clinic_id', $branch->clinic_id)->select('patients.id');
        $types = DB::table('identity_document_types as t')
            ->leftJoin('identity_document_type_translations as tr', function (JoinClause $join): void {
                $join->on('tr.document_type_id', '=', 't.id')->where('tr.locale_code', app()->getLocale())->whereNull('tr.deleted_at');
            });
        $name = DB::raw('coalesce(tr.display_name, t.name) as name');
        $documents = (clone $types)->join('patient_identity_documents as d', 't.id', '=', 'd.document_type_id')
            ->where('d.clinic_id', $branch->clinic_id)->where('d.patient_id', $patient)->whereIn('d.patient_id', $visible)
            ->orderByDesc('d.is_primary')->orderByDesc('d.id')
            ->get(['d.id', 'd.issuing_country_code', 'd.document_number_encrypted', 'd.issued_on', 'd.expires_on', 'd.is_primary', 'd.verified_at', $name])
            ->map(function ($row) {
                $number = Crypt::decryptString($row->document_number_encrypted);
                unset($row->document_number_encrypted);
                $row->masked = '••••'.(mb_strlen($number) > 4 ? mb_substr($number, -4) : '');

                return $row;
            });
        $result = ['documents' => $documents];
        if ($this->policy->create($actor, $branch)) {
            $result['types'] = $types->where('t.is_active', true)->orderBy('t.country_code')->orderBy('name')
                ->get(['t.id', 't.country_code', $name]);
        }

        return $result;
    }

    /** @param array<string, mixed> $data */
    public function change(User $actor, ClinicBranch $branch, int $patient, string $action, #[\SensitiveParameter] array $data, ?int $id = null): void
    {
        try {
            DB::transaction(function () use ($actor, $branch, $patient, $action, $data, $id): void {
                $clinic = $branch->clinic_id;
                $branch = ClinicBranch::where('clinic_id', $clinic)->findOrFail($branch->id);
                abort_unless(match ($action) {
                    'document' => $this->policy->create($actor, $branch),
                    'verifyDocument', 'primary' => $this->policy->update($actor, $branch),
                    default => false,
                }, 403);
                $current = $this->patients->clinicalPatients($branch)->where('patients.clinic_id', $clinic)->lockForUpdate()->findOrFail($patient);
                if (in_array($current->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
                }
                $now = now()->utc();
                $key = ['clinic_id' => $clinic, 'patient_id' => $patient];
                if ($action === 'document') {
                    $type = IdentityDocumentType::query()->where('is_active', true)
                        ->where('id', $data['document_type_id'])->sharedLock()->first();
                    if (! $type) {
                        $this->invalid();
                    }
                    $number = PatientDocumentNumber::normalize($data['document_number']);
                    if (! $type->accepts($number)) {
                        throw ValidationException::withMessages(['document_number' => __('The document number does not match the selected type.')]);
                    }
                    $values = PatientDocumentNumber::protect($clinic, $type->id, $number);
                    if (PatientIdentityDocument::query()->where('clinic_id', $clinic)->where('document_type_id', $type->id)
                        ->where('document_number_hmac', $values['document_number_hmac'])->exists()) {
                        $this->invalid();
                    }
                    $id = PatientIdentityDocument::query()->insertGetId($key + $values + [
                        'document_type_id' => $type->id, 'issuing_country_code' => $type->country_code,
                        'issued_on' => $data['issued_on'], 'expires_on' => $data['expires_on'] ?? null, 'created_at' => $now,
                    ]);
                } else {
                    $rows = DB::table('patient_identity_documents')->where($key);
                    $target = (clone $rows)->where('id', $id);
                    $record = (clone $target)->lockForUpdate()->firstOrFail(['document_type_id', 'expires_on', 'verified_at', 'is_primary', 'document_number_hmac']);
                    if ($record->expires_on && $record->expires_on < $now->toDateString()) {
                        $this->invalid();
                    }
                    if ($action === 'verifyDocument') {
                        if ($record->verified_at || ! hash_equals($record->document_number_hmac, PatientDocumentNumber::digest($clinic, $record->document_type_id, $data['document_number']))) {
                            $this->invalid();
                        }
                        $target->update(['verified_at' => $now, 'verified_by' => $actor->id]);
                    } else {
                        if (! $record->verified_at) {
                            $this->invalid();
                        }
                        if ($record->is_primary) {
                            return;
                        }
                        $rows->where('is_primary', true);
                        $old = (clone $rows)->lockForUpdate()->value('id');
                        if ($old !== null) {
                            $rows->update(['is_primary' => false]);
                            $this->audit->record('patient_identity_document.demoted', 'patient_identity_document', $old, $actor, clinicId: $clinic);
                        }
                        $target->update(['is_primary' => true]);
                    }
                }
                $entity = 'patient_identity_document';
                $event = $this->audit->record($entity.'.'.strtolower($action), $entity, $id, $actor, clinicId: $clinic);
                $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'patient_id' => [null, (string) $patient]]);
            }, 3);
        } catch (QueryException $error) {
            if (in_array((string) $error->getCode(), ['23000', '23505'], true) && str_contains($error->getSql(), 'patient_identity_documents')) {
                $this->invalid();
            }
            // Never propagate SQL bindings or the original exception to application logs.
            throw new RuntimeException('Patient document write failed.');
        }
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['record' => __('Check the patient record and selected details.')]);
    }
}
