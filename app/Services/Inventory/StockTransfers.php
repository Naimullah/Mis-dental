<?php

namespace App\Services\Inventory;

use App\Enums\StockTransactionType;
use App\Enums\StockTransferStatus;
use App\Models\Inventory\StockTransactionLine;
use App\Policies\StockTransactionLinePolicy;
use Brick\Math\BigDecimal;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\StockTransfer;
use App\Models\Users\User;
use App\Policies\StockTransferPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Writes for stock transfers. A branch reaches a transfer only when it holds one of its two locations.
 * Each change and its audit record share one transaction.
 */
final class StockTransfers
{
    private const TAKEN = 'This transfer number is already in use, including archived transfers.';

    public function __construct(private readonly StockTransferPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, array $data, ?int $id = null): void
    {
        try {
            DB::transaction(function () use ($actor, $clinic, $branch, $data, $id): void {
                $branch = $this->authorize($actor, $clinic, $branch, $id === null ? 'create' : 'update');
                if ($id === null) {
                    $transfer = new StockTransfer;
                    $transfer->clinic_id = $clinic->id;
                    $transfer->transfer_no = $data['transfer_no'];
                    $transfer->requested_by = $actor->id;
                } else {
                    $transfer = $this->locked($clinic, $branch, $id);
                    $this->requireRequested($transfer);
                }
                $before = $id === null ? [] : $transfer->getAttributes();
                $transfer->fill($data);
                if ($id !== null && ! $transfer->isDirty()) {
                    return;
                }
                if ($id && $this->items($transfer)->exists()) {
                    $this->fail('status', 'Cancel the request to change a transfer with items.');
                }
                $this->checkLocations($transfer, $branch);
                if (! $transfer->save()) {
                    throw new RuntimeException('Could not save stock transfer.');
                }
                $this->record($actor, $transfer, $id === null ? 'created' : 'updated', $before);
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail('transfer_no', self::TAKEN);
        }
    }

    private function items(StockTransfer $transfer): \Illuminate\Database\Query\Builder
    {
        return DB::table('stock_transfer_items')->where(['clinic_id' => $transfer->clinic_id, 'transfer_id' => $transfer->id]);
    }

    public function addItem(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $data): void {
            $branch = $this->authorize($actor, $clinic, $branch, 'update');
            $transfer = $this->locked($clinic, $branch, $id);
            $this->requireRequested($transfer);
            $this->checkLocations($transfer, $branch);
            $rights = app(StockTransactionLinePolicy::class)->abilities($actor, $clinic, $branch);
            abort_unless($rights['view'] && $this->branchOf($clinic->id, $transfer->from_location_id) === $branch->id, 403);
            $quantity = BigDecimal::of($data['quantity_base']);
            $lot = isset($data['lot_id']) ? (int) $data['lot_id'] : null;
            $item = (int) $data['item_id'];
            $key = ['item_id' => $item, 'lot_id' => $lot];
            if (! $quantity->isPositive() || $this->items($transfer)->where($key)->exists()) {
                $this->fail('quantity_base', 'Enter a positive quantity for a new transfer item.');
            }
            $stock = $key + ['stock_location_id' => $transfer->from_location_id];
            $lines = app(StockTransactionLines::class);
            $lines->validateStock($actor, $branch, new StockTransactionLine($stock + ['quantity_delta_base' => (string) $quantity]), $rights['lots']);
            $balance = DB::table('stock_balances')->where('clinic_id', $clinic->id)->where($stock)
                ->lockForUpdate()->selectRaw('CAST(quantity_base AS TEXT) AS qty')->first();
            if (! $balance || $quantity->isGreaterThan($balance->qty)) {
                $this->fail('quantity_base', 'Insufficient stock at this location or lot.');
            }
            $money = $lines->currency($branch->currency_code);
            $cost = $this->verifiedCost($clinic->id, $stock, $money);
            $line = $this->items($transfer)->insertGetId($key + ['clinic_id' => $clinic->id, 'transfer_id' => $id,
                'quantity_base' => (string) $quantity, 'unit_cost_snapshot' => $cost, 'currency_code' => $money['currency'], 'minor_units' => $money['places']]);
            if (! $quantity->isEqualTo($this->items($transfer)->where('id', $line)->selectRaw('CAST(quantity_base AS TEXT) AS qty')->first()->qty)) {
                $this->fail('quantity_base', 'Check the source lines before posting.');
            }
            $log = $this->audit->record('stock_transfer_item.created', 'stock_transfer_item', $line, $actor, clinicId: $clinic->id, branchId: $branch->id);
            $this->audit->recordChanges($log, ['transfer_id' => [null, (string) $id], 'quantity_base' => [null, (string) $quantity]]);
        }, 3);
    }

    /** Do not choose a valuation method when the source has conflicting costs. */
    private function verifiedCost(int $clinic, array $stock, array $money): string
    {
        $rows = DB::table('stock_transaction_lines as d')->join('stock_transactions as h', fn ($j) => $j
            ->on('h.clinic_id', 'd.clinic_id')->on('h.id', 'd.transaction_id'))
            ->where('d.clinic_id', $clinic)->whereNotNull('h.posted_at')->where($stock)
            ->selectRaw('d.id, CAST(d.unit_cost_snapshot AS TEXT) AS cost')->get();
        $audit = app(StockLineAudit::class)->currencies($clinic, $rows->pluck('id')->all());
        if ($rows->pluck('cost')->unique()->count() !== 1 || $rows->contains(fn ($row) => ($audit[$row->id] ?? null) !== $money)) {
            $this->fail('status', 'Transfer cost or currency requires review.');
        }

        return $rows->first()->cost;
    }

    public function move(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, bool $receive): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $receive): void {
            $branch = $this->authorize($actor, $clinic, $branch, 'update');
            $transfer = $this->locked($clinic, $branch, $id);
            $location = $receive ? $transfer->to_location_id : $transfer->from_location_id;
            abort_unless($this->branchOf($clinic->id, $location) === $branch->id, 403);
            abort_unless(app(StockTransactionLinePolicy::class)->abilities($actor, $clinic, $branch)['post'], 403);
            $type = $receive ? StockTransactionType::TransferIn : StockTransactionType::TransferOut;
            $target = $receive ? StockTransferStatus::Received : StockTransferStatus::Shipped;
            if ($transfer->status === $target || (! $receive && $transfer->status === StockTransferStatus::Received)) {
                return;
            }
            if ($transfer->status !== ($receive ? StockTransferStatus::Shipped : StockTransferStatus::Approved)) {
                $this->fail('status', 'This status change is not allowed.');
            }
            $this->checkLocations($transfer, $branch);
            $money = app(StockTransactionLines::class)->currency($branch->currency_code);
            if (! $receive) {
                $destination = ClinicBranch::where('clinic_id', $clinic->id)->sharedLock()
                    ->findOrFail($this->branchOf($clinic->id, $transfer->to_location_id));
                if ($destination->currency_code !== $money['currency']) {
                    $this->fail('status', 'Transfer cost or currency requires review.');
                }
            }
            $values = [];
            foreach ($this->items($transfer)->selectRaw('*, CAST(quantity_base AS TEXT) AS qty, CAST(unit_cost_snapshot AS TEXT) AS cost')->orderBy('item_id')->get() as $line) {
                $stock = ['stock_location_id' => $location, 'item_id' => $line->item_id, 'lot_id' => $line->lot_id];
                if ($money['currency'] !== $line->currency_code || $money['places'] !== $line->minor_units
                    || (! $receive && $this->verifiedCost($clinic->id, $stock, $money) !== $line->cost)) {
                    $this->fail('status', 'Transfer cost or currency requires review.');
                }
                $values[] = $stock + ['quantity_delta_base' => ($receive ? '' : '-').$line->qty, 'unit_cost_snapshot' => $line->cost];
            }
            $posted = app(StockPosting::class)->source($actor, $branch, $type, $id, $values, $money, null);
            $before = $transfer->getAttributes();
            $transfer->status = $target;
            $transfer->setAttribute($receive ? 'received_at' : 'shipped_at', $posted->posted_at);
            $transfer->saveOrFail();
            $this->record($actor, $transfer, $target->value, $before);
        }, 3);
    }

    public function approve(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $branch = $this->authorize($actor, $clinic, $branch, 'approve');
            $transfer = $this->locked($clinic, $branch, $id);
            $this->requireRequested($transfer);
            abort_unless($this->branchOf($transfer->clinic_id, $transfer->from_location_id) === (int) $branch->id, 403);
            $this->checkLocations($transfer, $branch);
            if (! $this->items($transfer)->exists()) {
                $this->fail('status', 'Add at least one line before posting.');
            }
            $before = $transfer->getAttributes();
            $transfer->approved_by = $actor->id;
            $transfer->status = StockTransferStatus::Approved;
            $transfer->saveOrFail();
            $this->record($actor, $transfer, 'approved', $before);
        });
    }

    public function cancel(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $branch = $this->authorize($actor, $clinic, $branch, 'cancel');
            $transfer = $this->locked($clinic, $branch, $id);
            if (! $transfer->status->canCancel()) {
                $this->fail('status', 'This transfer cannot be cancelled.');
            }
            $before = $transfer->getAttributes();
            $transfer->status = StockTransferStatus::Cancelled;
            if (! $transfer->save()) {
                throw new RuntimeException('Could not cancel stock transfer.');
            }
            $this->record($actor, $transfer, 'cancelled', $before);
        });
    }

    public function archive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->changeArchive($actor, $clinic, $branch, $id, false);
    }

    public function restore(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->changeArchive($actor, $clinic, $branch, $id, true);
    }

    private function changeArchive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, bool $restore): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $restore): void {
            $branch = $this->authorize($actor, $clinic, $branch, 'update');
            $transfer = $this->locked($clinic, $branch, $id, $restore);
            $this->requireRequested($transfer);
            if (in_array($id, config("stock_transfers.held_ids.{$clinic->id}", []), true)
                || in_array($transfer->transfer_no, config("stock_transfers.protected_codes.{$clinic->id}", []), true)) {
                $this->fail('status', 'This stock transfer is protected.');
            }
            if ($restore) {
                $this->checkLocations($transfer, $branch);
            }
            $before = $transfer->getAttributes();
            if (! ($restore ? $transfer->restore() : $transfer->delete())) {
                throw new RuntimeException('Could not change stock transfer archive state.');
            }
            $this->record($actor, $transfer, $restore ? 'restored' : 'archived', $before);
        });
    }

    private function authorize(User $actor, Clinic $clinic, ClinicBranch $branch, string $action): ClinicBranch
    {
        $current = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $location = ClinicBranch::where('clinic_id', $current->id)->sharedLock()->findOrFail($branch->id);
        abort_unless($this->policy->abilities($actor, $current, $location)[$action] ?? false, 403);

        return $location;
    }

    private function locked(Clinic $clinic, ClinicBranch $branch, int $id, bool $archived = false): StockTransfer
    {
        $query = StockTransfer::where('clinic_id', $clinic->id);
        if ($archived) {
            $query->onlyTrashed();
        }
        $transfer = $query->lockForUpdate()->findOrFail($id);
        $ends = DB::table('stock_locations')->where('clinic_id', $clinic->id)->whereIn('id', [$transfer->from_location_id, $transfer->to_location_id]);
        if (! $ends->where('branch_id', $branch->id)->exists()) {
            abort(404);
        }

        return $transfer;
    }

    private function branchOf(int $clinicId, int $locationId): int
    {
        return (int) DB::table('stock_locations')->where(['clinic_id' => $clinicId, 'id' => $locationId])->value('branch_id');
    }

    /** Both ends are usable locations of the clinic, and the acting branch holds one of them. */
    private function checkLocations(StockTransfer $transfer, ClinicBranch $branch): void
    {
        $branches = [];
        foreach (['from_location_id', 'to_location_id'] as $field) {
            $location = DB::table('stock_locations as l')
                ->join('clinic_branches as b', fn (JoinClause $join) => $join->on('b.clinic_id', '=', 'l.clinic_id')->on('b.id', '=', 'l.branch_id'))
                ->where(['l.clinic_id' => $transfer->clinic_id, 'l.id' => $transfer->getAttribute($field), 'l.status' => 'active', 'b.status' => 'active'])
                ->whereNull('l.deleted_at')->sharedLock()->first(['l.branch_id']);
            if ($location === null) {
                $this->fail($field, 'Choose an active stock location of this clinic.');
            }
            $branches[] = (int) $location->branch_id;
        }
        if (! in_array((int) $branch->id, $branches, true)) {
            $this->fail('from_location_id', 'One of the two locations must belong to this branch.');
        }
    }

    private function requireRequested(StockTransfer $transfer): void
    {
        if ($transfer->status !== StockTransferStatus::Requested) {
            $this->fail('status', 'Only requested transfers allow this action.');
        }
    }

    /** @param array<string,mixed> $before */
    private function record(User $actor, StockTransfer $transfer, string $event, array $before): void
    {
        $log = $this->audit->record('stock_transfer.'.$event, 'stock_transfer', $transfer->id, $actor, clinicId: $transfer->clinic_id);
        $changes = [];
        foreach ($transfer->getAttributes() as $field => $value) {
            $changes[$field] = [isset($before[$field]) ? (string) $before[$field] : null, $value === null ? null : (string) $value];
        }
        $this->audit->recordChanges($log, $changes);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
