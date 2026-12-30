<?php

namespace App\Services\Inventory;

use App\Enums\BranchStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Users\User;
use App\Policies\InventoryLotPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class InventoryLots
{
    private const TAKEN = 'This item already has that lot code, including archived lots.';

    public function __construct(private readonly InventoryLotPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, array $data, ?int $id = null): void
    {
        $branches = $this->policy->authorize($actor, $clinic, $id === null ? 'create' : 'update');
        try {
            DB::transaction(function () use ($actor, $clinic, $data, $id, $branches): void {
                if ($id === null) {
                    $lot = new InventoryLot;
                    $lot->clinic_id = $clinic->id;
                    $lot->item_id = (int) $data['item_id'];
                    $lot->lot_code = $data['lot_code'];
                } else {
                    $lot = InventoryLot::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
                }
                $lot->fill(array_intersect_key($data, array_flip(InventoryLot::EDITABLE)));
                $this->validateLot($lot);
                $old = $id === null ? [] : $this->assignments($lot)->orderBy('stock_location_id')->pluck('stock_location_id')->all();
                $next = array_map('intval', $data['location_ids'] ?? $old);
                sort($next);
                $all = array_unique([...$old, ...$next]);
                $allowed = $all === [] ? [] : self::locations($clinic, $branches)->whereIn('s.id', $all)
                    ->orderBy('s.id')->lockForUpdate()->pluck('s.id')->all();
                if (array_diff($all, $allowed) !== []) {
                    $this->fail('location_ids', 'Choose active locations in your authorized branches.');
                }

                $changes = [];
                foreach ($lot->getDirty() as $key => $value) {
                    $changes[$key] = [$lot->getOriginal($key), $value === null ? null : (string) $value];
                }
                if ($changes !== [] && ! $lot->save()) {
                    throw new RuntimeException('Lot write cancelled.');
                }
                if ($old !== $next) {
                    $removed = array_diff($old, $next);
                    if ($removed && Schema::hasTable('stock_balances') && DB::table('stock_balances')
                        ->where('clinic_id', $clinic->id)->where('lot_id', $lot->id)->whereIn('stock_location_id', $removed)->exists()) {
                        $this->fail('location_ids', 'This lot is protected, assigned or in use.');
                    }
                    $this->assignments($lot)->whereIn('stock_location_id', $removed)->delete();
                    foreach (array_diff($next, $old) as $location) {
                        DB::table('inventory_lot_locations')->insert(['clinic_id' => $clinic->id, 'lot_id' => $lot->id, 'stock_location_id' => $location]);
                    }
                    $changes['location_ids'] = [implode(',', $old), implode(',', $next)];
                }
                if ($changes !== []) {
                    $this->record($actor, $lot, $id === null ? 'created' : 'updated', $changes);
                }
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail('lot_code', self::TAKEN);
        }
    }

    private function validateLot(InventoryLot $lot): void
    {
        $item = InventoryItem::where('clinic_id', $lot->clinic_id)->where('is_active', true)
            ->where('lot_tracking', true)->lockForUpdate()->find($lot->item_id);
        if (! $item) {
            $this->fail('item_id', 'Choose a lot-tracked item.');
        }
        if ($item->expiry_tracking && ! $lot->expiry_date) {
            $this->fail('expiry_date', 'This item requires an expiry date.');
        }
        if ($lot->received_on && $lot->expiry_date && $lot->received_on > $lot->expiry_date) {
            $this->fail('received_on', 'Receipt cannot follow expiry.');
        }
        if (! $lot->exists || $lot->trashed()) {
            $codes = InventoryLot::withTrashed()->where('clinic_id', $lot->clinic_id)
                ->where('item_id', $lot->item_id)->when($lot->exists, fn ($q) => $q->whereKeyNot($lot->id));
            // SQLite lower() only folds ASCII. Check non-ASCII codes under the same item lock.
            if (DB::getDriverName() === 'sqlite' && preg_match('/[^\x00-\x7F]/', $lot->lot_code)) {
                $folded = mb_strtolower($lot->lot_code);
                $taken = $codes->pluck('lot_code')->contains(fn ($code) => mb_strtolower($code) === $folded);
            } else {
                $taken = $codes->whereRaw('lower(lot_code) = lower(?)', [$lot->lot_code])->exists();
            }
            if ($taken) {
                $this->fail('lot_code', self::TAKEN);
            }
        }
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'archive');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $lot = InventoryLot::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            if (in_array($id, config("inventory_lots.held_ids.{$clinic->id}", []), true)
                || in_array(mb_strtolower($lot->lot_code), array_map('mb_strtolower', config("inventory_lots.protected_codes.{$clinic->id}", [])), true)
                || $this->hasDependents($lot)) {
                $this->fail('lot', 'This lot is protected, assigned or in use.');
            }
            if (! $lot->delete()) {
                throw new RuntimeException('Lot archive cancelled.');
            }
            $this->record($actor, $lot, 'archived', ['deleted_at' => [null, (string) $lot->deleted_at]]);
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'restore');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $lot = InventoryLot::onlyTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            $this->validateLot($lot);
            $before = (string) $lot->deleted_at;
            if (! $lot->restore()) {
                throw new RuntimeException('Lot restore cancelled.');
            }
            $this->record($actor, $lot, 'restored', ['deleted_at' => [$before, null]]);
        });
    }

    /** Include historical rows. Match the ID component even for composite tenant references. */
    private function hasDependents(InventoryLot $lot): bool
    {
        $refs = DB::getDriverName() === 'sqlite'
            ? DB::select(<<<'SQL'
                SELECT t.name AS child_table, f."from" AS child_column
                FROM sqlite_master t JOIN pragma_foreign_key_list(t.name) f
                WHERE t.type = 'table' AND f."table" = 'inventory_lots' COLLATE NOCASE
                  AND (f."to" = 'id' COLLATE NOCASE OR f."to" IS NULL)
                SQL)
            : DB::select(<<<'SQL'
                SELECT n.nspname || '.' || t.relname AS child_table, a.attname AS child_column
                FROM pg_constraint fk JOIN pg_class t ON t.oid = fk.conrelid
                JOIN pg_namespace n ON n.oid = t.relnamespace
                JOIN pg_attribute p ON p.attrelid = fk.confrelid AND p.attname = 'id'
                JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = fk.conkey[array_position(fk.confkey, p.attnum)]
                WHERE fk.contype = 'f' AND fk.confrelid = 'inventory_lots'::regclass
                SQL);
        foreach ($refs as $ref) {
            if (DB::table($ref->child_table)->where('clinic_id', $lot->clinic_id)->where($ref->child_column, $lot->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @param list<int> $branches */
    public static function locations(Clinic $clinic, array $branches): Builder
    {
        return DB::table('stock_locations as s')->join('clinic_branches as b', 'b.id', '=', 's.branch_id')
            ->where('s.clinic_id', $clinic->id)->where('b.clinic_id', $clinic->id)->whereIn('b.id', $branches)
            ->where('b.status', BranchStatus::Active)->where('s.status', 'active')->whereNull('s.deleted_at');
    }

    private function assignments(InventoryLot $lot): Builder
    {
        return DB::table('inventory_lot_locations')->where('clinic_id', $lot->clinic_id)->where('lot_id', $lot->id);
    }

    /** Stock writers must call this inside their posting transaction, after authorizing the movement. */
    public function requireUsable(User $actor, Clinic $clinic, int $itemId, int $lotId, int $locationId): InventoryLot
    {
        $branches = $this->policy->authorize($actor, $clinic, 'view');
        $lot = InventoryLot::where('clinic_id', $clinic->id)->where('item_id', $itemId)->lockForUpdate()->findOrFail($lotId);
        $this->validateLot($lot);
        $location = self::locations($clinic, $branches)->where('s.id', $locationId)->sharedLock()->first(['b.time_zone']);
        if (! $location || ! $this->assignments($lot)->where('stock_location_id', $locationId)->exists()) {
            $this->fail('location_ids', 'The lot is unavailable at this location.');
        }
        $today = now($location->time_zone)->toDateString();
        if ($lot->expiredOn($today)) {
            $this->fail('expiry_date', 'Expired lots cannot be used.');
        }
        if ($lot->received_on && $lot->received_on > $today) {
            $this->fail('received_on', 'This lot has not been received yet.');
        }

        return $lot;
    }

    /** @param array<string,array{string|null,string|null}> $changes */
    private function record(User $actor, InventoryLot $lot, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.inventory_lot_'.$event, 'inventory_lot', $lot->id, $actor, clinicId: $lot->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
