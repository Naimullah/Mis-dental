<?php

namespace App\Services\Prescriptions;

use App\Models\Audit\AuditLog;
use App\Models\Prescriptions\Prescription;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PrescriptionSafety
{
    use ValidatesPrescriptionItems;

    public function __construct(private readonly PrescriptionEvidence $evidence, private readonly AuditTrail $audit) {}

    /** A new draft audit invalidates earlier reviews even if the draft is edited back to its original values. */
    public function version(Prescription $row): string
    {
        $revision = DB::table('audit_logs')->where(['clinic_id' => $row->clinic_id, 'entity_type' => 'prescription',
            'entity_id' => (string) $row->id])->whereIn('action', ['prescription.created', 'prescription.updated'])
            ->orderByDesc('id')->value('id');

        // Include item changes even if the original text is subsequently restored.
        $itemRevision = DB::table('audit_logs as l')->join('audit_log_changes as c', 'c.audit_log_id', '=', 'l.id')
            ->where(['l.clinic_id' => $row->clinic_id, 'l.entity_type' => 'prescription_item',
                'c.field' => 'prescription_id', 'c.new_value' => (string) $row->id])
            ->orderByDesc('l.id')->value('l.id');

        return $this->digest([$revision, $itemRevision, $row->getRawOriginal()]);
    }

    /** @param list<array<string, string|null>> $items */
    public function fingerprint(Prescription $row, array $items): string
    {
        return $this->snapshot($row, $items)['fingerprint'];
    }

    /**
     * Return the same records we fingerprint so the clinician sees the context being attested.
     * @param list<array<string, string|null>>|null $items
     * @return array{items:array<mixed>, allergies:array<mixed>, medications:array<mixed>, catalog:array<mixed>, fingerprint:string}
     */
    public function snapshot(Prescription $row, ?array $items = null): array
    {
        $items ??= $this->evidence->items($row);
        $history = static fn (string $table) => DB::table($table)
            ->where(['clinic_id' => $row->clinic_id, 'patient_id' => $row->patient_id])->orderBy('id')->sharedLock()->get()->all();
        $allergies = $history('patient_allergies');
        $medications = $history('patient_medications');
        // Catalog changes invalidate a draft review. The separate issued-text digest
        // remains independent of later catalog changes.
        $catalog = DB::table('prescription_items as p')
            ->leftJoin('medicines as m', 'm.id', 'p.medicine_id')
            ->leftJoin('medicine_ingredients as link', fn ($j) => $j->on('link.medicine_id', 'm.id')->whereNull('link.deleted_at'))
            ->leftJoin('ingredients as i', fn ($j) => $j->on('i.id', 'link.ingredient_id')->whereNull('i.deleted_at'))
            ->where('p.clinic_id', $row->clinic_id)->where('p.prescription_id', $row->id)
            ->orderBy('p.id')->orderBy('i.id')
            ->get(['p.id', 'p.medicine_id', 'p.medicine_name_snapshot', 'm.generic_name', 'm.is_active', 'm.deleted_at', 'i.id as ingredient_id', 'i.name'])
            ->groupBy('id')->values()->map(function ($lines) {
                $first = $lines->first();
                $current = $first->is_active && ! $first->deleted_at && $first->generic_name === $first->medicine_name_snapshot;

                return ['medicine_id' => $first->medicine_id,
                    'ingredients' => $current ? $lines->whereNotNull('ingredient_id')->map(fn ($line) => [
                        'id' => $line->ingredient_id, 'name' => $line->name,
                    ])->values()->all() : []];
            })->all();
        $fingerprint = $this->digest([$this->version($row), $items, $allergies, $medications, $catalog]);

        return compact('items', 'allergies', 'medications', 'fingerprint', 'catalog');
    }

    public function ready(Prescription $row, int $signer): bool
    {
        try {
            $this->verifyReview($row, $signer);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function verifyReview(Prescription $row, int $signer): string
    {
        $items = $this->items($row);
        $review = $this->evidence->review($row);
        if (! $review || $review['reviewed_by'] !== $signer || $review['blockers'] !== 0
            || ! $review['reviewed_at'] || $review['reviewed_at'] > now()->utc()->toDateTimeString()
            || ! hash_equals($this->fingerprint($row, $items), $review['fingerprint'])) {
            $this->blocked();
        }

        return $this->digest($items);
    }

    /** @return list<array<string, string|null>> */
    public function issuedItems(Prescription $row): array
    {
        $items = $this->items($row);
        $log = AuditLog::where(['clinic_id' => $row->clinic_id, 'entity_type' => 'prescription',
            'entity_id' => (string) $row->id, 'action' => 'prescription.signed', 'actor_id' => $row->signed_by, 'result' => 'success'])->first();
        if (! $log || ! $this->audit->verify($log)) {
            $this->blocked();
        }
        $change = DB::table('audit_log_changes')->where(['audit_log_id' => $log->getKey(), 'field' => 'issued_items_digest'])->first();
        if (! $change || ! is_string($change->new_value) || ! $this->audit->verifyChange([
            'audit_log_id' => $change->audit_log_id, 'field' => $change->field, 'old_value' => $change->old_value,
            'new_value' => $change->new_value, 'integrity_hash' => $change->integrity_hash,
        ]) || ! hash_equals($this->digest($items), $change->new_value)) {
            $this->blocked();
        }

        return $items;
    }

    /** @return list<array<string, string|null>> */
    private function items(Prescription $row): array
    {
        if (! $this->evidence->available() || ! ($items = $this->evidence->items($row))) {
            $this->blocked();
        }
        $this->validateItems($items);

        return $items;
    }

    /** @param array<mixed> $items */
    public function validateItems(array $items): void
    {
        if (! $items) {
            $this->blocked();
        }
        $rules = $this->itemRules();
        foreach ($items as $item) {
            if (array_diff_key($item, $rules) || validator($item, $rules)->fails()) {
                $this->blocked();
            }
        }
    }

    /** @param array<mixed> $values */
    private function digest(array $values): string
    {
        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function blocked(): never
    {
        throw ValidationException::withMessages(['prescription' => __('Verified items and a current safety review are required.')]);
    }
}
