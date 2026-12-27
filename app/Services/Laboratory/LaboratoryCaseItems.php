<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryCaseStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseItem;
use App\Models\Users\User;
use App\Policies\LaboratoryCaseItemPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Adds, edits, removes and restores the lines of one laboratory case. A unit cost is never rounded: more decimals than
 * the currency allows are refused. One transaction per action with the patient and case rows locked, and its audit
 * record inside it; the description is never written to the audit. Nothing is deleted.
 */
final class LaboratoryCaseItems
{
    public function __construct(
        private readonly LaboratoryCaseItemPolicy $policy,
        private readonly LaboratoryCases $cases,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /** The case the lines belong to, or 404 when this branch may not see it. */
    public function case(User $actor, ClinicBranch $branch, int $caseId): LaboratoryCase
    {
        $this->policy->authorize($actor, $branch, 'view');

        return $this->cases->visible($actor, $branch)->findOrFail($caseId);
    }

    /** What can still change on this case: whole lines ('lines'), the quote only ('cost'), or nothing. */
    public function editable(ClinicBranch $branch, LaboratoryCase $case): ?string
    {
        $open = $this->patients->clinicalPatients($branch)->whereKey($case->patient_id)
            ->whereNotIn('status', [PatientStatus::Deceased->value, PatientStatus::Merged->value])->exists();

        return match (true) {
            ! $open => null,
            $case->status === LaboratoryCaseStatus::Ordered => 'lines',
            in_array($case->status, [LaboratoryCaseStatus::Sent, LaboratoryCaseStatus::Received], true) => 'cost',
            default => null,
        };
    }

    /**
     * Sum of the live lines per currency, each line rounded half up to the currency's decimals. No conversion.
     *
     * @return list<array{currency_code: string, total: string}>
     */
    public function totals(LaboratoryCase $case): array
    {
        $scales = DB::table('currencies')->pluck('minor_units', 'code');
        $totals = [];
        foreach (LaboratoryCaseItem::where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->orderBy('currency_code')->get() as $item) {
            $code = $item->currency_code;
            $totals[$code] = ($totals[$code] ?? BigDecimal::zero())->plus($this->lineTotal($item, max(0, (int) $scales[$code])));
        }

        return array_map(fn (string $code): array => ['currency_code' => $code,
            'total' => (string) $totals[$code]->toScale(max(0, (int) $scales[$code]), RoundingMode::HalfUp)], array_keys($totals));
    }

    public function lineTotal(LaboratoryCaseItem $item, int $decimals): BigDecimal
    {
        return BigDecimal::of($item->quantity)->multipliedBy($item->quoted_unit_cost)->toScale(max(0, $decimals), RoundingMode::HalfUp);
    }

    /** @param array<string, mixed> $data Validated by LaboratoryCaseItemRequest. */
    public function create(User $actor, ClinicBranch $branch, int $caseId, array $data): void
    {
        DB::transaction(function () use ($actor, $branch, $caseId, $data): void {
            [$branch, $case, $editable] = $this->locked($actor, $branch, $caseId, 'create');
            if ($editable !== 'lines') {
                $this->fail('status', 'Lines can only be added while the case is ordered.');
            }
            $item = new LaboratoryCaseItem($data);
            $item->forceFill(['clinic_id' => $branch->clinic_id, 'case_id' => $case->id]);
            $this->assertService($case, $item->lab_service_id);
            $this->assertCurrency($item->currency_code);
            $this->assertDecimals($item);
            $this->save($item);
            $this->record($actor, $item, 'created', ['lab_service_id' => [null, (string) $item->lab_service_id],
                'quantity' => [null, $item->quantity], 'quoted_unit_cost' => [null, $item->quoted_unit_cost],
                'currency_code' => [null, $item->currency_code]]);
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ClinicBranch $branch, int $caseId, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $branch, $caseId, $id, $data): void {
            [, $case, $editable] = $this->locked($actor, $branch, $caseId, 'update');
            $item = $this->item($case, $id);
            if ($editable === null) {
                $this->fail('status', 'The lines of this case can no longer be changed.');
            }
            $old = $item->getAttributes();
            $item->fill($data);
            $dirty = array_keys($item->getDirty());
            if ($editable === 'cost' && array_diff($dirty, ['quoted_unit_cost', 'currency_code']) !== []) {
                $this->fail('status', 'After a case is sent, only the unit cost and currency can change.');
            }
            if ($dirty === []) {
                return;
            }
            // A service or currency retired later stays; only a newly chosen one is checked.
            if ($item->isDirty('lab_service_id')) {
                $this->assertService($case, $item->lab_service_id);
            }
            if ($item->isDirty('currency_code')) {
                $this->assertCurrency($item->currency_code);
            }
            if ($item->isDirty(['quoted_unit_cost', 'currency_code'])) {
                $this->assertDecimals($item);
            }
            $changes = [];
            foreach ($dirty as $field) {
                $changes[$field] = $field === 'description' ? [null, 'changed'] : [(string) $old[$field], (string) $item->getAttribute($field)];
            }
            $this->save($item);
            $this->record($actor, $item, 'updated', $changes);
        }, 3);
    }

    public function remove(User $actor, ClinicBranch $branch, int $caseId, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $caseId, $id): void {
            [, $case, $editable] = $this->locked($actor, $branch, $caseId, 'update');
            $item = $this->item($case, $id);
            if ($editable !== 'lines') {
                $this->fail('status', 'Lines can only be removed while the case is ordered.');
            }
            if (! $item->delete()) {
                throw new RuntimeException('Laboratory case item removal cancelled.');
            }
            $this->record($actor, $item, 'removed');
        }, 3);
    }

    public function restore(User $actor, ClinicBranch $branch, int $caseId, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $caseId, $id): void {
            [, $case, $editable] = $this->locked($actor, $branch, $caseId, 'update');
            $item = LaboratoryCaseItem::onlyTrashed()->where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])
                ->lockForUpdate()->findOrFail($id);
            if ($editable !== 'lines') {
                $this->fail('status', 'Lines can only be restored while the case is ordered.');
            }
            if (! $this->belongsToLaboratory($case, $item->lab_service_id)) {
                $this->fail('status', 'This line belongs to another laboratory and cannot be restored.');
            }
            if (! $item->restore()) {
                throw new RuntimeException('Laboratory case item restore cancelled.');
            }
            $this->record($actor, $item, 'restored');
        }, 3);
    }

    /** @return array{ClinicBranch, LaboratoryCase, string|null} */
    private function locked(User $actor, ClinicBranch $branch, int $caseId, string $action): array
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
        $this->policy->authorize($actor, $branch, $action);
        $case = $this->cases->visible($actor, $branch)->lockForUpdate()->findOrFail($caseId);
        $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($case->patient_id);

        return [$branch, $case, $this->editable($branch, $case)];
    }

    private function item(LaboratoryCase $case, int $id): LaboratoryCaseItem
    {
        return LaboratoryCaseItem::where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->lockForUpdate()->findOrFail($id);
    }

    private function belongsToLaboratory(LaboratoryCase $case, int $serviceId): bool
    {
        return DB::table('laboratory_service_catalog')->where(['id' => $serviceId, 'clinic_id' => $case->clinic_id,
            'laboratory_id' => $case->laboratory_id])->exists();
    }

    private function assertService(LaboratoryCase $case, int $serviceId): void
    {
        if (! DB::table('laboratory_service_catalog')->where(['id' => $serviceId, 'clinic_id' => $case->clinic_id,
            'laboratory_id' => $case->laboratory_id, 'is_active' => true])->whereNull('deleted_at')->sharedLock()->first()) {
            $this->fail('lab_service_id', "Choose an active service of this case's laboratory.");
        }
    }

    private function assertCurrency(string $code): void
    {
        if (! DB::table('currencies')->where(['code' => $code, 'is_active' => true])->sharedLock()->first()) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
    }

    private function assertDecimals(LaboratoryCaseItem $item): void
    {
        $allowed = (int) DB::table('currencies')->where('code', $item->currency_code)->value('minor_units');
        if (strlen(rtrim(explode('.', $item->quoted_unit_cost.'.')[1], '0')) > $allowed) {
            $this->fail('quoted_unit_cost', 'This currency does not allow that many decimal places.');
        }
    }

    private function save(LaboratoryCaseItem $item): void
    {
        $wanted = [$item->quantity, $item->quoted_unit_cost];
        if (! $item->save()) {
            throw new RuntimeException('Laboratory case item write cancelled.');
        }
        // Refuse silent precision loss on SQLite's numeric storage.
        $stored = LaboratoryCaseItem::findOrFail($item->id);
        if ([$stored->quantity, $stored->quoted_unit_cost] !== $wanted) {
            $this->fail('quoted_unit_cost', 'This price cannot be stored exactly.');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, LaboratoryCaseItem $item, string $event, array $changes = []): void
    {
        $log = $this->audit->record('clinic.laboratory_case_item_'.$event, 'laboratory_case_item', $item->id, $actor, clinicId: $item->clinic_id);
        if ($changes !== []) {
            $this->audit->recordChanges($log, $changes);
        }
    }
}
