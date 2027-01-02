<?php

namespace App\Services\Prescriptions;

use App\Enums\PrescriptionReviewStatus as Status;
use App\Models\Audit\AuditLog;
use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionItem;
use App\Models\Prescriptions\PrescriptionSafetyReview;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\Schema;

class PrescriptionEvidence
{
    public function available(): bool
    {
        return Schema::hasTable('prescription_items') && Schema::hasTable('prescription_safety_reviews');
    }

    /** @return list<array<string, string|null>> Frozen, ordered item fields for this clinic and prescription. */
    public function items(Prescription $prescription): array
    {
        return array_values(PrescriptionItem::where(['clinic_id' => $prescription->clinic_id, 'prescription_id' => $prescription->id])
            ->orderBy('id')->sharedLock()->get()
            ->map(static fn (PrescriptionItem $item) => $item->only(PrescriptionItem::FIELDS))->all());
    }

    /** @return array{fingerprint:string, reviewed_by:int, reviewed_at:string, blockers:int}|null */
    public function review(Prescription $prescription): ?array
    {
        $rows = PrescriptionSafetyReview::where(['clinic_id' => $prescription->clinic_id, 'prescription_id' => $prescription->id])
            ->orderBy('id')->sharedLock()->get();
        // A later warning supersedes a completion even after that warning is decided.
        $last = $rows->last();
        if (! $last || $last->review_status !== Status::Completed || $rows->contains('review_status', Status::Pending)) {
            return null;
        }

        $audit = app(AuditTrail::class);
        $logs = AuditLog::where(['clinic_id' => $prescription->clinic_id, 'entity_type' => 'prescription_safety_review', 'result' => 'success'])
            ->whereIn('entity_id', $rows->modelKeys())->get()->groupBy('entity_id');
        foreach ($rows as $row) {
            $events = $logs->get($row->id);
            $decision = $events?->firstWhere('action', 'prescription_safety_review.'.$row->review_status->value);
            if (! $decision || (int) $decision->actor_id !== $row->reviewed_by || ! $audit->verify($decision)
                || $row->reviewed_at > $last->reviewed_at) {
                return null;
            }
            if ($row->review_status !== Status::Completed) {
                $warning = $events->firstWhere('action', 'prescription_safety_review.created');
                if (! $warning || ! $audit->verify($warning)) {
                    return null;
                }
            }
        }

        return ['reviewed_by' => $last->reviewed_by, 'reviewed_at' => $last->reviewed_at,
            'fingerprint' => $last->context_fingerprint, 'blockers' => 0];
    }
}
