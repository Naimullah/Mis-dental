<?php

namespace App\Services\Inventory;

use App\Enums\PatientStatus;
use App\Enums\StockTransactionType;
use App\Enums\TreatmentMaterialUsageStatus;
use App\Enums\TreatmentSessionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\TreatmentMaterialUsage;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\TreatmentMaterialUsagePolicy;
use App\Services\Audit\AuditTrail;
use App\Services\TreatmentPlans\TreatmentSessionService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class TreatmentMaterialUsages
{
    public function __construct(
        private readonly TreatmentMaterialUsagePolicy $policy,
        private readonly TreatmentSessionService $sessions,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly InventoryLots $lots,
        private readonly MaterialUsageAudit $audit,
    ) {}

    /** @return array{TreatmentSession,array<string,bool>} */
    public function context(User $actor, ClinicBranch $branch, int $sessionId, string $action = 'view'): array
    {
        $abilities = $this->policy->abilities($actor, $branch);
        abort_unless($abilities[$action] ?? false, 403);
        $query = $this->sessions->visible($actor, $branch);
        if ($action !== 'view') {
            $query->lockForUpdate();
        }
        $session = $query->findOrFail($sessionId);
        $patients = $this->patients->clinicalPatients($branch);
        if ($action !== 'view') {
            $patients->lockForUpdate();
        }
        $patient = $patients->findOrFail($session->patient_id);
        $abilities['editable'] = in_array($session->status, [TreatmentSessionStatus::InProgress, TreatmentSessionStatus::Completed], true)
            && ! in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true);

        return [$session, $abilities];
    }

    /**
     * @param  array<string,bool>  $abilities
     * @return Builder<TreatmentMaterialUsage>
     */
    public function visible(TreatmentSession $session, array $abilities): Builder
    {
        $query = TreatmentMaterialUsage::where('treatment_material_usages.clinic_id', $session->clinic_id)
            ->where('treatment_material_usages.session_id', $session->id);
        if (! $abilities['procedures']) {
            $query->whereNull('treatment_material_usages.procedure_id');
        }
        if (! $abilities['lots']) {
            $query->whereNull('treatment_material_usages.lot_id');
        }

        return $query;
    }

    /** @param array<string,mixed> $data */
    public function save(User $actor, ClinicBranch $branch, int $sessionId, array $data, ?int $id = null): void
    {
        DB::transaction(function () use ($actor, $branch, $sessionId, $data, $id): void {
            $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->sharedLock()->findOrFail($branch->id);
            [$session, $abilities] = $this->context($actor, $branch, $sessionId, $id === null ? 'create' : 'update');
            if (! $abilities['editable']) {
                $this->fail('status', 'This session is read-only for material usage.');
            }
            $row = $id === null ? new TreatmentMaterialUsage : $this->visible($session, $abilities)->lockForUpdate()->findOrFail($id);
            $currency = DB::table('currencies')->where('code', $branch->currency_code)->where('is_active', true)->sharedLock()->first();
            if (! $currency) {
                $this->fail('unit_cost_snapshot', 'An active branch currency is required.');
            }
            if (($data['expected_currency'] ?? $branch->currency_code) !== $currency->code) {
                $this->fail('unit_cost_snapshot', 'Check the branch currency and re-enter the unit cost.');
            }
            unset($data['expected_currency']);
            $before = [];
            if ($id === null) {
                $row->clinic_id = $session->clinic_id;
                $row->session_id = $session->id;
            } else {
                if ($row->status !== TreatmentMaterialUsageStatus::Draft) {
                    $this->fail('status', 'Only draft material usage can be edited.');
                }
                $original = $this->audit->currencies($session->clinic_id, [$id])[$id] ?? null;
                if (! $original || $original['currency'] !== $currency->code || $original['places'] !== (int) $currency->minor_units) {
                    $this->fail('unit_cost_snapshot', 'The original currency cannot be confirmed for editing.');
                }
                $this->checkProcedure($session, $row->procedure_id);
                $before = $row->getAttributes();
                $before['base_unit_code'] = InventoryItem::withTrashed()->where('clinic_id', $session->clinic_id)
                    ->whereKey($row->item_id)->value('base_unit_code');
            }
            $row->fill($data);
            abort_if($row->procedure_id !== null && ! $abilities['procedures'], 403);
            $this->checkProcedure($session, $row->procedure_id);
            $item = $this->validateStock($actor, $branch, $row, $abilities['lots']);
            if ($id !== null && ! $row->isDirty()) {
                return;
            }
            $this->persist($row, $data);
            $this->audit->record($row, $actor, $currency->code, (int) $currency->minor_units, $item->base_unit_code, $before);
        });
    }

    private function checkProcedure(TreatmentSession $session, ?int $id): void
    {
        if ($id !== null && ! DB::table('session_procedures')->where('clinic_id', $session->clinic_id)
            ->where('session_id', $session->id)->where('id', $id)->whereIn('status', ['performed', 'signed'])->sharedLock()->first()) {
            $this->fail('procedure_id', 'Choose a performed or signed procedure from this session.');
        }
    }

    private function validateStock(User $actor, ClinicBranch $branch, TreatmentMaterialUsage $row, bool $lotAccess): InventoryItem
    {
        $item = InventoryItem::where('clinic_id', $branch->clinic_id)->where('is_active', true)->lockForUpdate()->find($row->item_id);
        if (! $item) {
            $this->fail('item_id', 'Choose an active item in this clinic.');
        }
        $precision = min(4, MeasurementUnit::query()->sharedLock()->findOrFail($item->base_unit_code)->precision);
        $quantity = BigDecimal::of($row->quantity_base);
        if (! $quantity->isPositive() || $quantity->strippedOfTrailingZeros()->getScale() > $precision) {
            throw ValidationException::withMessages(['quantity_base' => __('This unit allows up to :places decimal places.', ['places' => $precision])]);
        }
        if (! InventoryLots::locations($branch->clinic, [$branch->id])->where('s.id', $row->stock_location_id)->sharedLock()->first()) {
            $this->fail('stock_location_id', 'Choose an active stock location in the session branch.');
        }
        abort_if(($item->lot_tracking || $row->lot_id !== null) && ! $lotAccess, 403);
        if ($item->lot_tracking !== ($row->lot_id !== null) || ($row->lot_id !== null &&
            ! InventoryLot::where('clinic_id', $branch->clinic_id)->where('item_id', $item->id)->whereKey($row->lot_id)->exists())) {
            $this->fail('lot_id', 'Choose an available lot for this item and location.');
        }
        if ($row->lot_id !== null) {
            $this->lots->requireUsable($actor, $branch->clinic, $item->id, $row->lot_id, $row->stock_location_id);
        }

        return $item;
    }

    /** @param array<string,mixed> $data */
    private function persist(TreatmentMaterialUsage $row, array $data): void
    {
        $fields = ['quantity_base', 'unit_cost_snapshot'];
        if (DB::getDriverName() === 'sqlite') {
            foreach ($fields as $field) {
                $value = (string) $data[$field];
                if (strlen($value) > 15 && ! BigDecimal::of($value)->isEqualTo((string) DB::scalar('SELECT CAST(? AS NUMERIC)', [$value]))) {
                    $this->fail($field, 'This value cannot be stored accurately.');
                }
            }
        }
        if (! $row->save()) {
            throw new RuntimeException('Could not save treatment material usage.');
        }
        $stored = TreatmentMaterialUsage::where('clinic_id', $row->clinic_id)->where('session_id', $row->session_id)->findOrFail($row->id);
        foreach ($fields as $field) {
            if (! BigDecimal::of((string) $data[$field])->isEqualTo($stored->getAttribute($field))) {
                $this->fail($field, 'This value cannot be stored accurately.');
            }
        }
    }

    public function post(User $actor, ClinicBranch $branch, int $session, int $id): void
    {
        $this->transition($actor, $branch, $session, $id, null);
    }

    public function reverse(User $actor, ClinicBranch $branch, int $session, int $id, string $reason): void
    {
        $this->transition($actor, $branch, $session, $id, $reason);
    }

    private function transition(User $actor, ClinicBranch $branch, int $sessionId, int $id, ?string $reason): void
    {
        DB::transaction(function () use ($actor, $branch, $sessionId, $id, $reason): void {
            $reverse = $reason !== null;
            [$session,$abilities] = $this->context($actor, $branch, $sessionId, $reverse ? 'reverse' : 'post');
            $row = $this->visible($session, $abilities)->lockForUpdate()->findOrFail($id);
            if (! $abilities['editable']) {
                $this->fail('status', 'This session is read-only for material usage.');
            }
            $this->checkProcedure($session, $row->procedure_id);
            $target = $reverse ? TreatmentMaterialUsageStatus::Reversed : TreatmentMaterialUsageStatus::Posted;
            if ($row->status === $target) {
                return;
            }
            if ($row->status !== ($reverse ? TreatmentMaterialUsageStatus::Posted : TreatmentMaterialUsageStatus::Draft)) {
                $this->fail('status', 'This action is invalid for the current usage status.');
            }
            $currency = $this->audit->currencies($row->clinic_id, [$id])[$id] ?? null;
            if (! $currency) {
                $this->fail('unit_cost_snapshot', 'The original currency cannot be confirmed for editing.');
            }
            $header = app(StockPosting::class)->source($actor, $branch, StockTransactionType::TreatmentUsage, $id, [[
                'item_id' => $row->item_id, 'lot_id' => $row->lot_id, 'stock_location_id' => $row->stock_location_id,
                'quantity_delta_base' => (string) BigDecimal::of($row->quantity_base)->negated(), 'unit_cost_snapshot' => $row->unit_cost_snapshot,
            ]], $currency, $reason);
            $before = $row->status->value;
            if (! $reverse) {
                $row->posted_at = $header->posted_at;
            }
            $row->status = $target;
            $row->saveOrFail();
            $trail = app(AuditTrail::class);
            $log = $trail->record('treatment_material_usage.'.$target->value, 'treatment_material_usage', $id, $actor, clinicId: $row->clinic_id);
            $trail->recordChanges($log, ['status' => [$before, $target->value], 'stock_transaction_id' => [null, (string) $header->id],
                'reason' => [null, $reason], 'posted_at' => [null, $reverse ? null : $row->getRawOriginal('posted_at')]]);
        });
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
