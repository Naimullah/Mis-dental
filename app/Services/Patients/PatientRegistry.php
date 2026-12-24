<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PatientRegistry
{
    public function __construct(private PatientBranchAccessPolicy $patients, private BranchMembershipAccess $access, private AuditTrail $audit) {}

    private function abilities(array $permissions): array
    {
        $has = fn (...$grants) => ! array_diff([P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, ...$grants], $permissions);

        return [
            'addresses' => $has(P::VIEW_PATIENT_ADDRESSES),
            'address' => $has(P::VIEW_PATIENT_ADDRESSES, P::MANAGE_PATIENT_ADDRESSES),
            'documents' => $has(P::VIEW_PATIENT_DOCUMENTS),
            'document' => $has(P::VIEW_PATIENT_DOCUMENTS, P::MANAGE_PATIENT_DOCUMENTS),
            'review' => $has(P::REVIEW_PATIENT_DUPLICATES),
            'verify' => $has(P::VERIFY_PATIENT_CONTACT, P::UPDATE_PATIENTS),
        ];
    }

    private function visible(ClinicBranch $branch)
    {
        return $this->patients->clinicalPatients($branch)->where('patients.clinic_id', $branch->clinic_id);
    }

    private function reviews(ClinicBranch $branch, int $patient)
    {
        $visible = $this->visible($branch)->select('patients.id');

        return DB::table('patient_duplicate_reviews')->where('clinic_id', $branch->clinic_id)
            ->where(fn ($q) => $q->where('candidate_patient_id', $patient)->orWhere('matched_patient_id', $patient))
            ->whereIn('candidate_patient_id', clone $visible)->whereIn('matched_patient_id', clone $visible);
    }

    public function profile(ClinicBranch $branch, int $patient, User $actor): array
    {
        $can = $this->abilities($this->access->permissions($actor, $branch));
        if (! in_array(true, $can, true)) {
            return ['can' => $can];
        }
        $this->visible($branch)->findOrFail($patient, ['patients.id']);
        $result = ['can' => $can];
        if ($can['addresses']) {
            $result['addresses'] = DB::table('patient_addresses as a')->join('administrative_areas as area', 'area.id', '=', 'a.administrative_area_id')
                ->where('a.clinic_id', $branch->clinic_id)->where('a.patient_id', $patient)->orderByDesc('a.id')
                ->get(['a.id', 'a.address_type', 'a.country_code', 'a.city_or_locality', 'a.neighborhood', 'a.street_address', 'a.landmark', 'a.postal_code', 'a.valid_from', 'a.valid_to', 'area.canonical_name as area']);
            if ($can['address']) {
                $result['areas'] = DB::table('administrative_areas')->where('is_active', true)->orderBy('country_code')->orderBy('canonical_name')->get(['id', 'country_code', 'canonical_name as name']);
            }
        }
        if ($can['documents']) {
            $result['documents'] = DB::table('patient_identity_documents as d')->join('identity_document_types as t', 't.id', '=', 'd.document_type_id')
                ->where('d.clinic_id', $branch->clinic_id)->where('d.patient_id', $patient)->orderByDesc('d.is_primary')->orderByDesc('d.id')
                ->get(['d.id', 'd.issuing_country_code', 'd.document_number_encrypted', 'd.issued_on', 'd.expires_on', 'd.is_primary', 'd.verified_at', 't.name'])
                ->map(function ($row) {
                    $number = Crypt::decryptString($row->document_number_encrypted);
                    unset($row->document_number_encrypted);
                    $row->masked = '••••'.(mb_strlen($number) > 4 ? mb_substr($number, -4) : '');

                    return $row;
                });
            if ($can['document']) {
                $result['types'] = DB::table('identity_document_types')->where('is_active', true)->orderBy('country_code')->orderBy('name')->get(['id', 'country_code', 'name']);
            }
        }
        if ($can['review']) {
            $rows = $this->reviews($branch, $patient)->orderByRaw('CASE WHEN result IS NULL THEN 0 ELSE 1 END')->orderByDesc('id')
                ->get(['id', 'candidate_patient_id', 'matched_patient_id', 'result', 'reviewed_at', 'notes']);
            $numbers = $this->visible($branch)->whereIn('patients.id', $rows->pluck('candidate_patient_id')->merge($rows->pluck('matched_patient_id')))
                ->pluck('patient_no', 'id');
            $result['reviews'] = $rows->map(function ($row) use ($numbers, $patient) {
                $row->other_id = $row->candidate_patient_id === $patient ? $row->matched_patient_id : $row->candidate_patient_id;
                $row->patient_no = $numbers[$row->other_id] ?? null;

                return $row;
            });
        }

        return $result;
    }

    public function change(User $actor, ClinicBranch $branch, int $patient, string $action, array $data, ?int $id = null): void
    {
        try {
            DB::transaction(function () use ($actor, $branch, $patient, $action, $data, $id) {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $ability = match ($action) {
                    'address', 'endAddress' => 'address',
                    'document','verifyDocument','primary' => 'document',
                    'open','decide' => 'review',
                    default => abort(403),
                };
                abort_unless($this->abilities($this->access->permissions($actor, $branch))[$ability], 403);
                $clinic = $branch->clinic_id;
                $key = ['clinic_id' => $clinic, 'patient_id' => $patient];
                $current = $this->visible($branch)->lockForUpdate()->findOrFail($patient);
                if (in_array($current->status, [PatientStatus::Deceased, PatientStatus::Merged], true) && $action !== 'decide') {
                    throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
                }
                $now = now()->utc();
                if ($ability === 'address') {
                    $rows = DB::table('patient_addresses')->where($key)->whereNull('valid_to');
                    if ($action === 'endAddress') {
                        $rows->where('id', $id)->firstOrFail();
                        $rows->update(['valid_to' => $now]);
                    } else {
                        $area = DB::table('administrative_areas')->where('id', $data['administrative_area_id'])->where('is_active', true)->first();
                        if (! $area) {
                            $this->invalid();
                        }
                        $rows->where('address_type', $data['address_type']);
                        $old = (clone $rows)->lockForUpdate()->value('id');
                        if ($old !== null) {
                            $rows->update(['valid_to' => $now]);
                            $this->audit->record('patient_address.ended', 'patient_address', $old, $actor, clinicId: $clinic);
                        }
                        $id = DB::table('patient_addresses')->insertGetId($key + ['country_code' => $area->country_code, 'valid_from' => $now, 'created_at' => $now] + $data);
                    }
                } elseif ($ability === 'document') {
                    $rows = DB::table('patient_identity_documents')->where($key);
                    if ($action === 'document') {
                        $type = DB::table('identity_document_types')->where('id', $data['document_type_id'])->where('is_active', true)->first();
                        if (! $type) {
                            $this->invalid();
                        }
                        $number = $this->number($data['document_number']);
                        $digest = $this->digest($clinic, $type->id, $number);
                        if (DB::table('patient_identity_documents')->where('clinic_id', $clinic)->where('document_type_id', $type->id)
                            ->where('document_number_hmac', $digest)->exists()) {
                            $this->invalid();
                        }
                        $id = DB::table('patient_identity_documents')->insertGetId($key + [
                            'document_type_id' => $type->id, 'issuing_country_code' => $type->country_code,
                            'document_number_encrypted' => Crypt::encryptString($number), 'document_number_hmac' => $digest,
                            'issued_on' => $data['issued_on'], 'expires_on' => $data['expires_on'] ?? null, 'created_at' => $now,
                        ]);
                    } else {
                        $target = (clone $rows)->where('id', $id);
                        $record = (clone $target)->lockForUpdate()->firstOrFail();
                        if ($record->expires_on && $record->expires_on < $now->toDateString()) {
                            $this->invalid();
                        }
                        if ($action === 'verifyDocument') {
                            if ($record->verified_at || ! hash_equals($record->document_number_hmac, $this->digest($clinic, $record->document_type_id, $this->number($data['document_number'])))) {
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
                } elseif ($action === 'open') {
                    $other = $this->visible($branch)->where('patient_no', $data['patient_no'])->whereKeyNot($patient)->value('id');
                    if (! $other || $this->reviews($branch, $patient)->whereNull('result')
                        ->where(fn ($q) => $q->where('candidate_patient_id', $other)->orWhere('matched_patient_id', $other))->exists()) {
                        $this->invalid();
                    }
                    $id = DB::table('patient_duplicate_reviews')->insertGetId(['clinic_id' => $clinic, 'candidate_patient_id' => $patient, 'matched_patient_id' => $other]);
                } else {
                    $review = $this->reviews($branch, $patient)->where('id', $id)->whereNull('result');
                    (clone $review)->lockForUpdate()->firstOrFail();
                    if ($review->update(['reviewed_by' => $actor->id, 'reviewed_at' => $now, 'result' => $data['result'], 'notes' => $data['notes'] ?? null]) !== 1) {
                        $this->invalid();
                    }
                }
                $entity = ['document' => 'patient_identity_document', 'address' => 'patient_address', 'review' => 'patient_duplicate_review'][$ability];
                $event = $this->audit->record($entity.'.'.strtolower($action), $entity, $id, $actor, clinicId: $clinic);
                $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'patient_id' => [null, (string) $patient]]);
            }, 3);
        } catch (QueryException $error) {
            if (in_array((string) $error->getCode(), ['23000', '23505'], true)
                && preg_match('/\bpatient_(addresses|identity_documents|duplicate_reviews)\b/', $error->getSql())) {
                $this->invalid();
            }
            // Database exceptions may include bound address or document values.
            throw new \RuntimeException('Patient registry write failed.');
        }
    }

    private function number(string $value): string
    {
        $value = mb_strtoupper(trim($value), 'UTF-8');
        if ($value === '') {
            $this->invalid();
        }

        return $value;
    }

    private function digest(int $clinic, int $type, string $number): string
    {
        $key = config('patient-registry.lookup_key');
        if (! is_string($key) || strlen($key) < 32) {
            throw ValidationException::withMessages(['document_number' => __('Document lookup is not configured.')]);
        }

        return hash_hmac('sha256', json_encode([$clinic, $type, $number], JSON_THROW_ON_ERROR), $key);
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['record' => __('Check the patient record and selected details.')]);
    }
}
