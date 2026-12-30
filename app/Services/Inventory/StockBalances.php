<?php

namespace App\Services\Inventory;

use App\Models\Branches\ClinicBranch;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use stdClass;

/**
 * @phpstan-type BalanceKey array{item_id:int, stock_location_id:int, lot_id:?int}
 */
final class StockBalances
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return BalanceKey */
    private function fields(StockTransactionLine|stdClass $row): array
    {
        return ['item_id' => (int) $row->item_id, 'stock_location_id' => (int) $row->stock_location_id,
            'lot_id' => $row->lot_id === null ? null : (int) $row->lot_id];
    }

    public function key(StockTransactionLine|stdClass $row): string
    {
        return $row->item_id.':'.$row->stock_location_id.':'.$row->lot_id;
    }

    private function posted(int $clinicId, ?int $branchId): Builder
    {
        return DB::table('stock_transaction_lines as d')
            ->join('stock_transactions as h', 'h.id', '=', 'd.transaction_id')
            ->join('stock_locations as s', 's.id', '=', 'd.stock_location_id')
            ->where('d.clinic_id', $clinicId)->where('h.clinic_id', $clinicId)->where('s.clinic_id', $clinicId)
            ->whereColumn('h.branch_id', 's.branch_id')->whereNotNull('h.posted_at')
            ->when($branchId !== null, fn ($query) => $query->where('h.branch_id', $branchId));
    }

    /**
     * Authoritative availability for posting and the existing branch-scoped line screen.
     *
     * @param  array<int, StockTransactionLine>  $lines
     * @return array<string,BigDecimal>
     */
    public function forLines(ClinicBranch $branch, array $lines): array
    {
        $keys = [];
        foreach ($lines as $line) {
            $keys[$this->key($line)] = $this->fields($line);
        }

        return $this->totals($branch->clinic_id, $branch->id, $keys);
    }

    /**
     * @param  array<string,BalanceKey>  $keys
     * @return array<string,BigDecimal>
     */
    private function totals(int $clinicId, ?int $branchId, array $keys): array
    {
        $totals = array_fill_keys(array_keys($keys), BigDecimal::zero());
        foreach (array_chunk($keys, 100) as $chunk) {
            $query = $this->posted($clinicId, $branchId)->where(function ($match) use ($chunk) {
                foreach ($chunk as $fields) {
                    $match->orWhere(fn ($q) => $q->where('d.item_id', $fields['item_id'])
                        ->where('d.stock_location_id', $fields['stock_location_id'])->where('d.lot_id', $fields['lot_id']));
                }
            })->select(['d.item_id', 'd.stock_location_id', 'd.lot_id']);
            if (DB::getDriverName() === 'pgsql') {
                $query->selectRaw('SUM(d.quantity_delta_base) AS delta')->groupBy('d.item_id', 'd.stock_location_id', 'd.lot_id');
            } else {
                // Add each decimal separately. SQLite SUM accumulates binary floating-point error.
                $query->selectRaw('CAST(d.quantity_delta_base AS TEXT) AS delta');
            }
            foreach ($query->cursor() as $row) {
                $key = $this->key($row);
                $totals[$key] = $totals[$key]->plus((string) $row->delta);
            }
        }

        return $totals;
    }

    /** @internal StockPosting holds the item locks until its transaction commits. */
    public function afterPosting(StockTransaction $header): void
    {
        if (DB::transactionLevel() < 1 || $header->posted_at === null) {
            throw new LogicException('Balance refresh requires a posted transaction and its item locks.');
        }
        // Older installations can still post to the ledger before the additive migration.
        if (! Schema::hasTable('stock_balances')) {
            return;
        }

        $keys = [];
        $affected = $this->posted($header->clinic_id, $header->branch_id)->where('h.id', $header->id)
            ->distinct()->get(['d.item_id', 'd.stock_location_id', 'd.lot_id']);
        foreach ($affected as $row) {
            $keys[$this->key($row)] = $this->fields($row);
        }
        if (! $keys) {
            throw new LogicException('No posted movements were found for this stock transaction.');
        }
        $this->sync($header->clinic_id, $header->branch_id, $keys);
    }

    /** Maintenance only. Return the number of missing or incorrect balances repaired. */
    public function rebuild(int $clinicId): int
    {
        return DB::transaction(function () use ($clinicId): int {
            if (! Schema::hasTable('stock_transactions') || ! Schema::hasTable('stock_transaction_lines')) {
                throw new LogicException('Stock ledger tables are required for a balance rebuild.');
            }
            $changed = 0;
            // Include archived items and acquire locks in the same order as StockPosting.
            DB::table('inventory_items')->where('clinic_id', $clinicId)->select('id')->lockForUpdate()
                ->chunkById(100, function ($items) use ($clinicId, &$changed): void {
                    $ids = $items->pluck('id');
                    $existing = DB::table('stock_balances')->where('clinic_id', $clinicId)->whereIn('item_id', $ids)
                        ->select(['item_id', 'stock_location_id', 'lot_id']);
                    $rows = $this->posted($clinicId, null)->whereIn('d.item_id', $ids)
                        ->select(['d.item_id', 'd.stock_location_id', 'd.lot_id'])->union($existing)->get();
                    $keys = [];
                    foreach ($rows as $row) {
                        $keys[$this->key($row)] = $this->fields($row);
                    }
                    $changed += $this->sync($clinicId, null, $keys);
                });

            return $changed;
        }, 3);
    }

    /** @param array<string,BalanceKey> $keys */
    private function sync(int $clinicId, ?int $branchId, array $keys): int
    {
        $changed = 0;
        $stamp = now()->utc()->format('Y-m-d H:i:s');
        foreach ($this->totals($clinicId, $branchId, $keys) as $key => $total) {
            $identity = ['clinic_id' => $clinicId] + $keys[$key];
            $row = DB::table('stock_balances')->where($identity);
            $previous = (clone $row)->lockForUpdate()->selectRaw('CAST(quantity_base AS TEXT) AS quantity')->first();
            if ($previous && $total->isEqualTo($previous->quantity)) {
                continue;
            }

            $quantity = (string) $total->toScale(4);
            if ($total->isNegative() || $total->isGreaterThanOrEqualTo('100000000000000')) {
                throw ValidationException::withMessages(['status' => __('This value cannot be stored accurately.')]);
            }
            $values = ['quantity_base' => $quantity, 'updated_at' => $stamp];
            $saved = $previous ? $row->update($values) === 1 : $row->insert($identity + $values);
            if (! $saved) {
                throw new RuntimeException('Stock balance write failed.');
            }
            if (DB::getDriverName() === 'sqlite' && ! $total->isEqualTo((string) $row->value('quantity_base'))) {
                throw ValidationException::withMessages(['status' => __('This value cannot be stored accurately.')]);
            }

            // Posting already signs the source movement. Rebuilds need their own correction evidence.
            if ($branchId === null) {
                $event = $this->audit->record('stock_balance.rebuilt', 'stock_balance', $key,
                    source: 'console', clinicId: $clinicId, scope: 'clinic');
                $this->audit->recordChanges($event, ['quantity_base' => [$previous?->quantity, $quantity]]);
            }
            $changed++;
        }

        return $changed;
    }
}
