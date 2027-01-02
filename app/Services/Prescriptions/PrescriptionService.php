<?php

namespace App\Services\Prescriptions;

use App\Enums\PrescriptionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Prescriptions\Prescription;
use App\Models\Users\User;
use App\Policies\PrescriptionPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PrescriptionService
{
    public function __construct(
        private readonly PrescriptionPolicy $policy,
        private readonly PrescriptionDirectory $directory,
        private readonly PrescriptionSafety $safety,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<Prescription> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $this->policy->authorize($actor, $branch, 'view');

        return Prescription::where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id])
            ->whereIn('patient_id', $this->directory->patients($branch)->select('patients.id'));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function perform(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): array
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data): array {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $can = $this->policy->authorize($actor, $branch, $action);
                $now = now()->utc()->toDateTimeString();
                if ($action === 'create') {
                    $row = new Prescription;
                    $row->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id,
                        'patient_id' => (int) $data['patient_id'], 'status' => PrescriptionStatus::Draft,
                        'prescription_no' => mb_strtoupper(trim($data['prescription_no']))]);
                    if (Prescription::where(['clinic_id' => $branch->clinic_id, 'prescription_no' => $row->prescription_no])->exists()) {
                        $this->duplicate();
                    }
                } else {
                    abort_if($id === null, 404);
                    $row = $this->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
                    if (! $row->status->permits($action)) {
                        throw ValidationException::withMessages(['status' => __('This action is unavailable in the current state.')]);
                    }
                    if (! hash_equals($this->safety->version($row), $data['version'] ?? '')) {
                        throw ValidationException::withMessages(['version' => __('This prescription changed. Reopen it and try again.')]);
                    }
                    if (in_array($action, ['sign', 'cancel-signed'], true)) {
                        abort_unless($this->policy->isPrescriber($actor, $branch, $row->dentist_id), 403);
                    }
                }

                $before = $row->exists ? $row->status->value : null;
                if ($action === 'print') {
                    $items = $this->safety->issuedItems($row);
                    $this->record($row, $actor, 'printed', $before);

                    return ['prescription_no' => $row->prescription_no, 'patient_id' => $row->patient_id,
                        'dentist_id' => $row->dentist_id, 'signed_by' => $row->signed_by, 'signed_at' => $row->signed_at,
                        'prescribed_at' => $row->prescribed_at, 'authored_locale_code' => $row->authored_locale_code, 'items' => $items];
                }

                if (in_array($action, ['create', 'update'], true)) {
                    if ($row->exists) {
                        $this->authorizeLinks($row, $can);
                    }
                    $row->dentist_id = (int) $data['dentist_id'];
                    $row->prescribed_at = $data['prescribed_at'];
                    foreach (['examination_id', 'session_id', 'authored_locale_code', 'notes'] as $field) {
                        if (array_key_exists($field, $data)) {
                            $row->setAttribute($field, $data[$field]);
                        }
                    }
                    $this->validateDraft($branch, $row, $can, $now);
                    $this->save($row);
                    $this->record($row, $actor, $action === 'create' ? 'created' : 'updated', $before);
                } elseif ($action === 'sign') {
                    $this->validateDraft($branch, $row, $can, $now);
                    $digest = $this->safety->verifyReview($row, $actor->id);
                    $row->forceFill(['status' => PrescriptionStatus::Signed, 'signed_by' => $actor->id, 'signed_at' => $now]);
                    // The database requires the corresponding signed audit entry in this transaction.
                    $this->record($row, $actor, 'signed', $before, ['issued_items_digest' => [null, $digest]]);
                    $this->save($row);
                } else {
                    if (! in_array($data['reason'] ?? null, ['duplicate', 'entered_in_error', 'replaced', 'no_longer_needed'], true)) {
                        throw ValidationException::withMessages(['reason' => __('Select a cancellation reason.')]);
                    }
                    $row->status = PrescriptionStatus::Cancelled;
                    $this->save($row);
                    $this->record($row, $actor, 'cancelled', $before, ['reason_code' => [null, $data['reason']]]);
                }

                return ['id' => $row->id, 'status' => $row->status->value];
            }, 3);
        } catch (QueryException $error) {
            if (str_contains($error->getMessage(), 'Prescription must be a new draft')
                || str_contains($error->getMessage(), 'prescriptions.clinic_id, prescriptions.prescription_no')) {
                $this->duplicate();
            }
            // Never forward SQL bindings to the exception reporter.
            throw new RuntimeException('Prescription transaction failed.');
        }
    }

    /** @param array<string, bool> $can */
    private function authorizeLinks(Prescription $row, array $can): void
    {
        abort_if(($row->examination_id && ! $can['examination']) || ($row->session_id && ! $can['session']), 403);
    }

    /** @param array<string, bool> $can */
    private function validateDraft(ClinicBranch $branch, Prescription $row, array $can, string $now): void
    {
        $this->authorizeLinks($row, $can);
        $patient = $this->directory->patients($branch)->where('patients.id', $row->patient_id)->lockForUpdate()->first();
        if (! $patient || in_array($patient->status, ['deceased', 'merged'], true)) {
            throw ValidationException::withMessages(['patient_id' => __('Select an available patient.')]);
        }
        if ($row->prescribed_at > $now) {
            throw ValidationException::withMessages(['prescribed_at' => __('The prescription time cannot be in the future.')]);
        }
        if (! $this->directory->dentists($branch, $row->prescribed_at)->where('d.id', $row->dentist_id)->exists()) {
            throw ValidationException::withMessages(['dentist_id' => __('The dentist must be active and assigned to this branch on that date.')]);
        }
        if ($row->authored_locale_code !== null && ! DB::table('locales')->where(['code' => $row->authored_locale_code, 'is_active' => true])->exists()) {
            throw ValidationException::withMessages(['authored_locale_code' => __('Select an active language.')]);
        }
        foreach (['examination' => $row->examination_id, 'session' => $row->session_id] as $kind => $source) {
            if ($source !== null && ! $this->directory->sources($branch, $row->patient_id, $row->dentist_id, $kind)
                ->where('id', $source)->sharedLock()->exists()) {
                throw ValidationException::withMessages([$kind.'_id' => __('Select a matching clinical record.')]);
            }
        }
    }

    private function save(Prescription $row): void
    {
        if (! $row->save()) {
            throw new RuntimeException('Prescription save failed.');
        }
    }

    private function duplicate(): never
    {
        throw ValidationException::withMessages(['prescription_no' => __('This prescription number is already in use.')]);
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(Prescription $row, User $actor, string $action, ?string $before, array $changes = []): void
    {
        $id = $this->audit->record('prescription.'.$action, 'prescription', $row->id, $actor, clinicId: $row->clinic_id);
        $this->audit->recordChanges($id, $changes + [
            'branch_id' => [null, (string) $row->branch_id], 'patient_id' => [null, (string) $row->patient_id],
            'status' => [$before, $row->status->value],
        ]);
    }
}
