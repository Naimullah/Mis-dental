<?php

namespace App\Services\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Enums\PatientDocumentStatus as Status;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientDocument as Document;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientDocumentPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class PatientDocumentService
{
    private const SOURCES = ['examination_id' => 'examinations', 'session_id' => 'treatment_sessions'];

    public function __construct(
        private readonly PatientDocumentPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly PatientDocumentFiles $files,
        private readonly PatientAccessJournal $journal,
        private readonly AuditTrail $audit,
        private readonly PatientDocumentToothService $teeth,
    ) {}

    /** @return array<string, mixed> */
    public function listing(User $actor, ClinicBranch $branch, int $patient): array
    {
        return DB::transaction(function () use ($actor, $branch, $patient): array {
            [$scope, $can, $query, $number] = $this->context($actor, $branch, $patient, 'view');
            $this->journal($branch, $patient);
            $sources = [];
            foreach (self::SOURCES as $field => $table) {
                if ($can['upload'] && $can[$field]) {
                    $sources[$field] = DB::table($table)->where($scope)->orderByDesc('id')->pluck('id');
                }
            }

            $rows = $query->orderByDesc('captured_at')->orderByDesc('id')->get();
            $tagged = $can['teeth_view'] ? $this->teeth->labelled($branch->clinic_id, array_values($rows->modelKeys())) : [];

            return [
                'patientNo' => $number, 'can' => $can, 'sources' => $sources,
                'languages' => DB::table('locales')->where('is_active', true)->orderBy('code')->pluck('code'),
                'teeth' => $can['teeth_create'] || $can['teeth'] ? $this->teeth->catalog($branch->clinic_id) : [],
                'documents' => $rows->map(
                    static fn (Document $row) => $row->only(['id', 'document_type', 'original_name', 'size_bytes', 'mime_type',
                        'captured_at', 'created_at', 'uploaded_by', 'status', 'examination_id', 'session_id', 'content_locale_code'])
                        + ['teeth' => $tagged[$row->getKey()] ?? []]
                ),
            ];
        });
    }

    /** @param array<string, mixed> $data */
    public function write(User $actor, ClinicBranch $branch, int $patient, string $action, ?int $id, array $data): int
    {
        $key = null;
        try {
            // Do not retry a transaction that stages a file outside SQLite.
            return DB::transaction(function () use ($actor, $branch, $patient, $action, $id, $data, &$key): int {
                abort_unless(in_array($action, ['upload', 'mark-error', 'supersede', 'teeth'], true), 403);
                [$scope, $can, $query] = $this->context($actor, $branch, $patient, $action);
                $old = null;
                if ($action !== 'upload') {
                    $old = $query->lockForUpdate()->findOrFail($id);
                    if ($old->status !== Status::Active) {
                        throw ValidationException::withMessages(['status' => __('This action is unavailable in the current state.')]);
                    }
                    if ($action !== 'teeth' && ! in_array($data['reason'] ?? null, Document::REASONS, true)) {
                        throw ValidationException::withMessages(['reason' => __('Select a correction reason.')]);
                    }
                }
                $tagged = $data['tooth_ids'] ?? [];
                if ($action === 'teeth') {
                    $added = array_values(array_diff(array_map(intval(...), $tagged), $this->teeth->ids($branch->clinic_id, $old->id)));
                    if ($added === []) {
                        throw ValidationException::withMessages(['tooth_ids' => __('Nothing to change.')]);
                    }
                    $this->teeth->add($actor, $old, $added);

                    return $old->id;
                }
                abort_if($tagged !== [] && ($action === 'mark-error' || ! $can['teeth_create']), 403);
                $new = null;
                if ($action !== 'mark-error') {
                    foreach (self::SOURCES as $field => $table) {
                        if (isset($data[$field])) {
                            abort_unless($can[$field], 403);
                            if (! DB::table($table)->where($scope)->where('id', $data[$field])->exists()) {
                                throw ValidationException::withMessages([$field => __('Check the linked clinical record.')]);
                            }
                        }
                    }
                    if (isset($data['content_locale_code']) && ! DB::table('locales')
                        ->where(['code' => $data['content_locale_code'], 'is_active' => true])->exists()) {
                        throw ValidationException::withMessages(['content_locale_code' => __('Select an active language.')]);
                    }
                    $now = now()->utc()->toDateTimeString();
                    if ($data['captured_at'] > $now) {
                        throw ValidationException::withMessages(['captured_at' => __('Capture time cannot be in the future.')]);
                    }
                    $key = bin2hex(random_bytes(32));
                    $metadata = $this->files->store($data['file'], $data['document_type'], $key);
                    $new = new Document;
                    $new->forceFill($scope + $metadata + [
                        'storage_key' => $key, 'document_type' => $data['document_type'], 'uploaded_by' => $actor->id,
                        'captured_at' => $data['captured_at'], 'created_at' => $now, 'status' => Status::Active,
                        'content_locale_code' => $data['content_locale_code'] ?? null,
                        'examination_id' => $data['examination_id'] ?? null, 'session_id' => $data['session_id'] ?? null,
                    ]);
                    if (! $new->save()) {
                        throw new RuntimeException('Document upload failed.');
                    }
                    $this->record($actor, $new, 'uploaded');
                    // Without the tooth permission a replacement keeps the old document's teeth unchanged.
                    if ($old && ! $can['teeth_create']) {
                        $tagged = $this->teeth->ids($branch->clinic_id, $old->id);
                    }
                    $this->teeth->add($actor, $new, $tagged);
                }
                if ($old) {
                    $old->status = $new ? Status::Superseded : Status::EnteredInError;
                    $event = $this->record($actor, $old, $old->status->value);
                    $this->audit->recordChanges($event, [
                        'reason_code' => [null, $data['reason']],
                        'replacement_id' => [null, $new ? (string) $new->id : null],
                    ]);
                    if (! $old->save()) {
                        throw new RuntimeException('Document correction failed.');
                    }
                }

                return $new->id ?? $old->id;
            });
        } catch (Throwable $e) {
            if ($key !== null) {
                $this->files->discard($key);
            }
            if ($e instanceof QueryException) {
                throw new RuntimeException('Clinical document transaction failed.');
            }
            throw $e;
        }
    }

    /** @return array{bytes:string, mime:string, name:string} */
    public function download(User $actor, ClinicBranch $branch, int $patient, int $id): array
    {
        return DB::transaction(function () use ($actor, $branch, $patient, $id): array {
            [, $can, $query] = $this->context($actor, $branch, $patient, 'download');
            $row = $query->lockForUpdate()->findOrFail($id);
            abort_unless($row->status === Status::Active || $can['history'], 403);
            $this->journal($branch, $patient);
            $bytes = $this->files->read($row);
            $this->record($actor, $row, 'downloaded');

            return ['bytes' => $bytes, 'mime' => $row->mime_type, 'name' => 'document-'.$id.'.'.Document::EXTENSIONS[$row->mime_type]];
        });
    }

    /** @return array{array<string,int>, array<string,bool>, Builder<Document>, string} */
    private function context(User $actor, ClinicBranch $branch, int $patient, string $action): array
    {
        $can = $this->policy->abilities($actor, $branch);
        abort_unless($can[$action] ?? false, 403);
        $person = $this->patients->clinicalPatients($branch)->findOrFail($patient, ['patients.id', 'patients.patient_no']);
        $scope = ['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient];
        $query = Document::where($scope);
        foreach (self::SOURCES as $field => $table) {
            if (! $can[$field]) {
                $query->whereNull($field);
            }
        }

        return [$scope, $can, $query, $person->getAttribute('patient_no')];
    }

    private function journal(ClinicBranch $branch, int $patient): void
    {
        try {
            $this->journal->record($branch->clinic_id, $branch->id, $patient, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);
        } catch (Throwable) {
            abort(503);
        }
    }

    private function record(User $actor, Document $row, string $event): string
    {
        return $this->audit->record('patient_document.'.$event, 'patient_document', $row->id, $actor, clinicId: $row->clinic_id);
    }
}
