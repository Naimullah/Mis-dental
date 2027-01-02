<?php

namespace App\Services\Inventory;

use App\Enums\StockTransactionType;
use App\Models\Branches\ClinicBranch;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use App\Models\Users\User;
use App\Policies\StockTransactionLinePolicy;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** All entry points run inside the caller's transaction with the header or source locked. */
final class StockPosting
{
    public function __construct(private readonly StockTransactionLines $lines, private readonly StockLineAudit $money,
        private readonly StockTransactionLinePolicy $policy, private readonly AuditTrail $audit,
        private readonly StockBalances $stockBalances) {}

    public function adjustment(User $actor, ClinicBranch $branch, StockTransaction $header, ?string $reason): void
    {
        $this->access($actor, $branch, $reason !== null);
        if ($reason !== null) {
            $this->compensate($actor, $branch, $header, $reason);
        } elseif ($header->posted_at === null) {
            $this->finish($actor, $branch, $header, $this->lines->currency($branch->currency_code));
        }
    }

    /**
     * @param  list<array{item_id:int,stock_location_id:int,lot_id:?int,quantity_delta_base:string,unit_cost_snapshot:string}>  $values
     * @param  array{currency:string,places:int}|null  $money
     */
    public function source(User $actor, ClinicBranch $branch, StockTransactionType $type, int $sourceId, array $values, ?array $money, ?string $reason): StockTransaction
    {
        $this->access($actor, $branch, $reason !== null);
        $field = match ($type) {
            StockTransactionType::GoodsReceipt => 'goods_receipt_id',
            StockTransactionType::TransferOut, StockTransactionType::TransferIn => 'transfer_id',
            StockTransactionType::TreatmentUsage => 'treatment_usage_id',
            default => throw new RuntimeException('Unsupported stock source.'),
        };
        $existing = StockTransaction::where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
            ->where('transaction_type', $type->value)->where($field, $sourceId)->lockForUpdate()->first();
        if ($reason !== null) {
            if (! $existing || ! $existing->posted_at) {
                $this->fail('The original stock transaction is missing.');
            }

            return $this->compensate($actor, $branch, $existing, $reason);
        }
        if ($existing || ! $values || $money === null) {
            $this->fail('Check the source lines before posting.');
        }
        $header = $this->makeHeader($actor, $branch, $type, $field, $sourceId);
        $this->lockItems($branch, array_column($values, 'item_id'));
        foreach ($values as $data) {
            if (in_array($type, [StockTransactionType::GoodsReceipt, StockTransactionType::TransferIn], true) && $data['lot_id'] !== null) {
                $this->assignLot($actor, $branch, $data['item_id'], $data['lot_id'], $data['stock_location_id']);
            }
            $this->makeLine($actor, $branch, $header, $data, $money);
        }
        $this->finish($actor, $branch, $header, $money);

        return $header;
    }

    private function access(User $actor, ClinicBranch $branch, bool $reverse): void
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Stock posting requires a transaction.');
        }
        $abilities = $this->policy->abilities($actor, $branch->clinic, $branch);
        abort_unless($abilities[$reverse ? 'reverse' : 'post'], 403);
    }

    private function assignLot(User $actor, ClinicBranch $branch, int $item, int $lot, int $location): void
    {
        abort_unless($this->policy->abilities($actor, $branch->clinic, $branch)['lots'], 403);
        InventoryLot::where('clinic_id', $branch->clinic_id)->where('item_id', $item)->lockForUpdate()->findOrFail($lot);
        InventoryLots::locations($branch->clinic, [$branch->id])->where('s.id', $location)->sharedLock()->firstOrFail();
        $key = ['clinic_id' => $branch->clinic_id, 'lot_id' => $lot, 'stock_location_id' => $location];
        if (! DB::table('inventory_lot_locations')->where($key)->exists()) {
            DB::table('inventory_lot_locations')->insert($key);
            $log = $this->audit->record('inventory_lot.assigned', 'inventory_lot', $lot, $actor, clinicId: $branch->clinic_id);
            $this->audit->recordChanges($log, ['stock_location_id' => [null, (string) $location]]);
        }
    }

    private function makeHeader(User $actor, ClinicBranch $branch, StockTransactionType $type, string $field, int $sourceId): StockTransaction
    {
        $header = new StockTransaction;
        $header->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'transaction_type' => $type,
            'transaction_no' => 'ST-'.strtoupper((string) Str::ulid()), $field => $sourceId])->saveOrFail();
        $log = $this->audit->record('stock_transaction.created', 'stock_transaction', $header->id, $actor, clinicId: $branch->clinic_id);
        $this->audit->recordChanges($log, [$field => [null, (string) $sourceId], 'transaction_type' => [null, $type->value],
            'transaction_no' => [null, $header->transaction_no], 'branch_id' => [null, (string) $branch->id]]);

        return $header;
    }

    /** @param array<string,mixed> $values
     * @param array{currency:string,places:int} $money */
    private function makeLine(User $actor, ClinicBranch $branch, StockTransaction $header, array $values, array $money): void
    {
        $line = new StockTransactionLine($values);
        $line->transaction_id = $header->id;
        $line->clinic_id = $branch->clinic_id;
        $item = $this->lines->validateStock($actor, $branch, $line, $this->policy->abilities($actor, $branch->clinic, $branch)['lots']);
        $this->lines->write($actor, $line, $money, $item->base_unit_code);
    }

    private function compensate(User $actor, ClinicBranch $branch, StockTransaction $original, string $reason): StockTransaction
    {
        $reason = SafeText::normalize($reason);
        if ($reason === '' || mb_strlen($reason) > 250 || SafeText::problem($reason) !== null) {
            throw ValidationException::withMessages(['reason' => __('Enter a reversal reason of up to 250 characters.')]);
        }
        if (! $original->posted_at || $original->reversal_of_id !== null) {
            $this->fail('This action is invalid for the current transaction.');
        }
        $existing = StockTransaction::where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
            ->where('reversal_of_id', $original->id)->lockForUpdate()->first();
        if ($existing?->posted_at) {
            return $existing;
        }
        $rows = $this->lines->rows($original)->orderBy('id')->get();
        $currencies = $this->money->currencies($branch->clinic_id, array_values($rows->pluck('id')->all()));
        $this->lockItems($branch, $rows->pluck('item_id')->all());
        $header = $this->makeHeader($actor, $branch, StockTransactionType::Reversal, 'reversal_of_id', $original->id);
        foreach ($rows as $line) {
            if (! isset($currencies[$line->id])) {
                $this->fail('The original currency cannot be confirmed for editing.');
            }
            $this->makeLine($actor, $branch, $header, [
                'item_id' => $line->item_id, 'lot_id' => $line->lot_id, 'stock_location_id' => $line->stock_location_id,
                'quantity_delta_base' => (string) BigDecimal::of($line->quantity_delta_base)->negated(),
                'unit_cost_snapshot' => $line->unit_cost_snapshot,
            ], $currencies[$line->id]);
        }
        $this->finish($actor, $branch, $header, null, $reason);

        return $header;
    }

    /** @param array<int,int> $ids */
    private function lockItems(ClinicBranch $branch, array $ids): void
    {
        // A new lot/location may have no ledger rows yet. Its item always exists.
        $ids = array_unique($ids);
        $locked = InventoryItem::where('clinic_id', $branch->clinic_id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        if ($locked->count() !== count($ids)) {
            $this->fail('Choose an active item in this clinic.');
        }
    }

    /** @param array{currency:string,places:int}|null $expected */
    private function finish(User $actor, ClinicBranch $branch, StockTransaction $header, ?array $expected, ?string $reason = null): void
    {
        $rows = $this->lines->rows($header)->orderBy('id')->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            $this->fail('Add at least one line before posting.');
        }
        $this->lockItems($branch, $rows->pluck('item_id')->all());
        $currencies = $this->money->currencies($branch->clinic_id, array_values($rows->pluck('id')->all()));
        $lotAccess = $this->policy->abilities($actor, $branch->clinic, $branch)['lots'];
        $groups = [];
        foreach ($rows as $line) {
            $this->lines->validateStock($actor, $branch, $line, $lotAccess);
            if (! isset($currencies[$line->id]) || ($expected !== null && $currencies[$line->id] !== $expected)) {
                $this->fail('The original currency cannot be confirmed for editing.');
            }
            $key = $this->key($line);
            $groups[$key] = ($groups[$key] ?? BigDecimal::zero())->plus($line->quantity_delta_base);
        }
        // A separate statement after the item locks sees the previous writer's commit.
        $balances = $this->balances($branch, $rows->all());
        foreach ($groups as $key => $net) {
            if ($balances[$key]->plus($net)->isNegative()) {
                $this->fail('Insufficient stock at this location or lot.');
            }
        }
        $stamp = now()->utc()->format('Y-m-d H:i:s');
        $log = $this->audit->record('stock_transaction.posted', 'stock_transaction', $header->id, $actor, clinicId: $branch->clinic_id);
        $this->audit->recordChanges($log, ['posted_at' => [null, $stamp], 'posted_by' => [null, (string) $actor->id], 'reason' => [null, $reason]]);
        $header->posted_at = CarbonImmutable::parse($stamp, 'UTC');
        $header->posted_by = $actor->id;
        $header->saveOrFail();
        $this->stockBalances->afterPosting($header);
    }

    public function key(StockTransactionLine $line): string
    {
        return $this->stockBalances->key($line);
    }

    /**
     * @param  array<int, StockTransactionLine>  $lines  Already scoped to this branch.
     * @return array<string,BigDecimal>
     */
    public function balances(ClinicBranch $branch, array $lines): array
    {
        return $this->stockBalances->forLines($branch, $lines);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['status' => __($message)]);
    }
}
