<?php

namespace App\Services\Inventory;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use App\Models\Users\User;
use App\Policies\StockTransactionLinePolicy;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class StockTransactionLines
{
    public function __construct(private readonly StockTransactionLinePolicy $policy, private readonly InventoryLots $lots, private readonly StockLineAudit $audit) {}

    /** @return Builder<StockTransactionLine> */
    public function rows(StockTransaction $header): Builder
    {
        return StockTransactionLine::where('stock_transaction_lines.clinic_id', $header->clinic_id)
            ->where('stock_transaction_lines.transaction_id', $header->id);
    }

    /** @return array{StockTransaction,array<string,bool>} */
    public function context(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, string $action = 'view'): array
    {
        $abilities = $this->policy->abilities($actor, $clinic, $branch);
        abort_unless($abilities[$action] ?? false, 403);
        $query = StockTransaction::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
            ->where(function ($q) use ($clinic, $branch) {
                $q->where('transaction_type', 'adjustment')->orWhereIn('reversal_of_id', StockTransaction::where('clinic_id', $clinic->id)
                    ->where('branch_id', $branch->id)->where('transaction_type', 'adjustment')->select('id'));
            });
        if ($action !== 'view') {
            $query->lockForUpdate();
        }
        $header = $query->findOrFail($id);
        abort_if(! $abilities['lots'] && $this->rows($header)->whereNotNull('lot_id')->exists(), 403);

        return [$header, $abilities];
    }

    /** @return array{currency:string,places:int<0,max>} */
    public function currency(string $code): array
    {
        $places = DB::table('currencies')->where('code', $code)->where('is_active', true)->sharedLock()->value('minor_units');
        if ($places === null) {
            $this->fail('unit_cost_snapshot', 'An active branch currency is required.');
        }

        return ['currency' => $code, 'places' => max(0, (int) $places)];
    }

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $data, ?int $lineId = null): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $data, $lineId): void {
            $branch = ClinicBranch::where('clinic_id', $clinic->id)->sharedLock()->findOrFail($branch->id);
            [$header,$abilities] = $this->context($actor, $clinic, $branch, $id, $lineId === null ? 'create' : 'update');
            if ($header->posted_at !== null || $header->reversal_of_id !== null) {
                $this->fail('status', 'Only draft adjustments can be edited.');
            }
            $line = $lineId === null ? new StockTransactionLine : $this->rows($header)->lockForUpdate()->findOrFail($lineId);
            $money = $this->currency($branch->currency_code);
            if (($data['expected_currency'] ?? null) !== $money['currency']) {
                $this->fail('unit_cost_snapshot', 'Check the branch currency and re-enter the unit cost.');
            }
            $before = [];
            if ($lineId !== null) {
                if (($this->audit->currencies($clinic->id, [$lineId])[$lineId] ?? null) !== $money) {
                    $this->fail('unit_cost_snapshot', 'The original currency cannot be confirmed for editing.');
                }
                $before = $line->getAttributes();
                $before['base_unit_code'] = InventoryItem::withTrashed()->where('clinic_id', $clinic->id)->whereKey($line->item_id)->value('base_unit_code');
            }
            unset($data['expected_currency']);
            $line->fill($data + ['lot_id' => null]);
            $line->clinic_id = $clinic->id;
            $line->transaction_id = $header->id;
            $item = $this->validateStock($actor, $branch, $line, $abilities['lots']);
            if ($line->isDirty()) {
                $this->write($actor, $line, $money, $item->base_unit_code, $before);
            }
        });
    }

    /** @param array{currency:string,places:int} $money
     * @param array<string,mixed> $before */
    public function write(User $actor, StockTransactionLine $line, array $money, string $unit, array $before = []): void
    {
        $values = [];
        foreach (['quantity_delta_base', 'unit_cost_snapshot'] as $field) {
            $values[$field] = BigDecimal::of((string) $line->getAttributes()[$field]);
            if (DB::getDriverName() === 'sqlite' && ! $values[$field]->isEqualTo((string) DB::scalar('SELECT CAST(? AS NUMERIC)', [(string) $values[$field]]))) {
                $this->fail($field, 'This value cannot be stored accurately.');
            }
        }
        if (! $line->save()) {
            throw new RuntimeException('Could not save stock line.');
        }
        $stored = StockTransactionLine::where('clinic_id', $line->clinic_id)->where('transaction_id', $line->transaction_id)->findOrFail($line->id);
        foreach ($values as $field => $value) {
            if (! $value->isEqualTo($stored->getAttribute($field))) {
                $this->fail($field, 'This value cannot be stored accurately.');
            }
        }
        $this->audit->record($line, $actor, $money['currency'], $money['places'], $unit, $before);
    }

    public function validateStock(User $actor, ClinicBranch $branch, StockTransactionLine $line, bool $lotAccess): InventoryItem
    {
        $item = InventoryItem::where('clinic_id', $branch->clinic_id)->where('is_active', true)->lockForUpdate()->find($line->item_id);
        if (! $item) {
            $this->fail('item_id', 'Choose an active item in this clinic.');
        }
        $unit = MeasurementUnit::query()->sharedLock()->findOrFail($item->base_unit_code);
        $precision = min(4, $unit->precision);
        $delta = BigDecimal::of((string) $line->getAttributes()['quantity_delta_base']);
        if ($delta->isZero() || $delta->strippedOfTrailingZeros()->getScale() > $precision) {
            throw ValidationException::withMessages(['quantity_delta_base' => __('This unit allows up to :places decimal places.', ['places' => $precision])]);
        }
        if (! InventoryLots::locations($branch->clinic, [$branch->id])->where('s.id', $line->stock_location_id)->sharedLock()->first()) {
            $this->fail('stock_location_id', 'Choose an active stock location in this branch.');
        }
        abort_if(($line->lot_id !== null || $item->lot_tracking) && ! $lotAccess, 403);
        if ($item->lot_tracking !== ($line->lot_id !== null)) {
            $this->fail('lot_id', 'Choose an available lot for this item and location.');
        }
        if ($line->lot_id !== null) {
            $this->lots->requireUsable($actor, $branch->clinic, $item->id, $line->lot_id, $line->stock_location_id);
        }

        return $item;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
