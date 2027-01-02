<?php

namespace App\Services\Prescriptions;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Enums\PrescriptionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Prescriptions\PrescriptionItem;
use App\Models\Users\User;
use App\Policies\PrescriptionItemPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientAccessJournal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class PrescriptionItemService
{
    public function __construct(
        private readonly PrescriptionItemPolicy $policy,
        private readonly PrescriptionService $prescriptions,
        private readonly PrescriptionSafety $safety,
        private readonly PatientAccessJournal $journal,
        private readonly AuditTrail $audit,
    ) {}

    /** @return array<string, mixed> */
    public function listing(User $actor, ClinicBranch $branch, int $prescription): array
    {
        $grants = $this->policy->grants($actor, $branch);
        abort_unless($grants['view'], 403);

        return DB::transaction(function () use ($actor, $branch, $prescription, $grants): array {
            $row = $this->prescriptions->visible($actor, $branch)->findOrFail($prescription);
            try {
                $this->journal->record($branch->clinic_id, $branch->id, $row->patient_id, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);
            } catch (Throwable) {
                abort(503);
            }
            $edit = $this->policy->canEdit($actor, $branch, $row);
            $items = PrescriptionItem::where(['clinic_id' => $branch->clinic_id, 'prescription_id' => $row->id])
                ->orderBy('id')->get()->map(static fn (PrescriptionItem $item) => $item->only(['id', ...PrescriptionItem::FIELDS])
                    + ($grants['medicines'] ? ['medicine_id' => $item->medicine_id] : []));

            return [
                'items' => $items, 'version' => $this->safety->version($row), 'status' => $row->status->value,
                'canCreate' => $edit && $grants['create'], 'canUpdate' => $edit && $grants['update'],
            ];
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function save(User $actor, ClinicBranch $branch, int $prescription, ?int $itemId, array $data): int
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $prescription, $itemId, $data): int {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                $grants = $this->policy->grants($actor, $branch);
                abort_unless($grants[$itemId === null ? 'create' : 'update'], 403);
                $row = $this->prescriptions->visible($actor, $branch)->lockForUpdate()->findOrFail($prescription);
                if ($row->status !== PrescriptionStatus::Draft) {
                    throw ValidationException::withMessages(['item' => __('Only draft prescriptions allow item changes.')]);
                }
                abort_unless($this->policy->canEdit($actor, $branch, $row), 403);
                $owner = ['clinic_id' => $branch->clinic_id, 'prescription_id' => $row->id];
                $item = $itemId === null ? new PrescriptionItem : PrescriptionItem::where($owner)->lockForUpdate()->findOrFail($itemId);
                if (! hash_equals($this->safety->version($row), $data['version'] ?? '')) {
                    throw ValidationException::withMessages(['version' => __('This prescription changed. Reopen it and try again.')]);
                }
                if (isset($data['medicine_id'])) {
                    abort_unless($grants['medicines'], 403);
                    $medicine = DB::table('medicines')->where('id', $data['medicine_id'])->where('is_active', true)
                        ->whereNull('deleted_at')->sharedLock()->first();
                    if (! $medicine || $medicine->generic_name !== $data['medicine_name_snapshot']) {
                        throw ValidationException::withMessages(['medicine_id' => __('Select an active medicine matching the name.')]);
                    }
                    $item->medicine_id = $medicine->id;
                } elseif ($item->medicine_name_snapshot !== $data['medicine_name_snapshot']
                    || ($grants['medicines'] && array_key_exists('medicine_id', $data))) {
                    $item->medicine_id = null;
                }
                $item->forceFill($owner + Arr::only($data, PrescriptionItem::FIELDS));
                if (! $item->isDirty()) {
                    return $item->getKey();
                }
                if (! $item->save()) {
                    throw new RuntimeException('Prescription item save failed.');
                }
                $action = $itemId === null ? 'prescription_item.created' : 'prescription_item.updated';
                $event = $this->audit->record($action, 'prescription_item', $item->getKey(), $actor, clinicId: $branch->clinic_id, branchId: $branch->id);
                $this->audit->recordChanges($event, [
                    'branch_id' => [null, (string) $branch->id], 'prescription_id' => [null, (string) $row->id],
                ]);

                return $item->getKey();
            }, 3);
        } catch (QueryException) {
            // SQL bindings may contain sensitive medication text.
            throw new RuntimeException('Prescription item transaction failed.');
        }
    }
}
