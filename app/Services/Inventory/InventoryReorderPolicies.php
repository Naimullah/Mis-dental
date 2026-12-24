<?php

namespace App\Services\Inventory;

use App\Enums\StockLocationStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryReorderPolicy;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockLocation;
use App\Models\Users\User;
use App\Policies\InventoryReorderPolicyPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class InventoryReorderPolicies
{
    public function __construct(private InventoryReorderPolicyPolicy $access, private AuditTrail $audit) {}

    /** @param array<string,mixed> $data Validated form data. */
    public function create(User $actor, Clinic $clinic, ClinicBranch $branch, array $data): void
    {
        $this->access->authorize($actor, $clinic, $branch, 'create');
        DB::transaction(function () use ($actor, $clinic, $branch, $data): void {
            $policy = new InventoryReorderPolicy;
            $policy->clinic_id = $clinic->id;
            $policy->item_id = (int) $data['item_id'];
            $policy->stock_location_id = (int) $data['stock_location_id'];
            [$item] = $this->parents($policy, $branch);
            $this->quantities($policy, $item, $data);
            $this->checkConflict($policy);
            try {
                $this->save($policy);
            } catch (UniqueConstraintViolationException) {
                $this->duplicate();
            }
            $this->record($actor, $policy, 'created', [
                'item_id' => [null, (string) $policy->item_id],
                'stock_location_id' => [null, (string) $policy->stock_location_id],
                'minimum_quantity' => [null, $policy->minimum_quantity],
                'reorder_quantity' => [null, $policy->reorder_quantity],
                'is_active' => [null, '1'],
            ]);
        });
    }

    /** @param array<string,mixed> $data Validated form data. */
    public function update(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $data): void
    {
        $this->access->authorize($actor, $clinic, $branch, 'update');
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $data): void {
            $policy = $this->locked($clinic, $branch, $id);
            [$item] = $this->parents($policy, $branch);
            $before = $policy->only(InventoryReorderPolicy::QUANTITIES);
            $this->quantities($policy, $item, $data);
            if ($policy->isDirty()) {
                $this->save($policy);
                $this->record($actor, $policy, 'updated', [
                    'minimum_quantity' => [$before['minimum_quantity'], $policy->minimum_quantity],
                    'reorder_quantity' => [$before['reorder_quantity'], $policy->reorder_quantity],
                ]);
            }
        });
    }

    public function setActive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, bool $active): void
    {
        $this->access->authorize($actor, $clinic, $branch, 'update');
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $active): void {
            $policy = $this->locked($clinic, $branch, $id);
            if ($policy->is_active === $active) {
                throw ValidationException::withMessages(['status' => __('The reorder policy already has this status.')]);
            }
            if ($active) {
                $this->parents($policy, $branch);
            }
            $policy->is_active = $active;
            $this->save($policy);
            $this->record($actor, $policy, $active ? 'activated' : 'deactivated', ['is_active' => $active ? ['0', '1'] : ['1', '0']]);
        });
    }

    public function archive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->access->authorize($actor, $clinic, $branch, 'update');
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $policy = $this->locked($clinic, $branch, $id);
            if ($policy->is_active) {
                throw ValidationException::withMessages(['status' => __('Deactivate the reorder policy before archiving it.')]);
            }
            [$item, $location] = $this->parents($policy, $branch, false);
            if (in_array($id, config('inventory_reorder_policies.held_ids'), true)
                || in_array($item->sku, config("inventory_reorder_policies.protected_skus.{$clinic->id}", []), true)
                || in_array($location->code, config("inventory_reorder_policies.protected_location_codes.{$clinic->id}", []), true)) {
                throw ValidationException::withMessages(['status' => __('This reorder policy is protected.')]);
            }
            if (! $policy->delete()) {
                throw new RuntimeException('Reorder policy archive cancelled.');
            }
            $this->record($actor, $policy, 'archived', ['deleted_at' => [null, $policy->deleted_at->toISOString()]]);
        });
    }

    public function restore(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->access->authorize($actor, $clinic, $branch, 'update');
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $policy = $this->locked($clinic, $branch, $id, true);
            $this->parents($policy, $branch);
            $this->checkConflict($policy);
            $archived = $policy->deleted_at->toISOString();
            if (! $policy->restore()) {
                throw new RuntimeException('Reorder policy restore cancelled.');
            }
            $this->record($actor, $policy, 'restored', ['deleted_at' => [$archived, null]]);
        });
    }

    private function locked(Clinic $clinic, ClinicBranch $branch, int $id, bool $archived = false): InventoryReorderPolicy
    {
        $query = InventoryReorderPolicy::where('clinic_id', $clinic->id)->whereIn('stock_location_id',
            StockLocation::withTrashed()->where('clinic_id', $clinic->id)->where('branch_id', $branch->id)->select('id'));
        if ($archived) {
            $query->onlyTrashed();
        }

        return $query->lockForUpdate()->findOrFail($id);
    }

    /** @return array{InventoryItem,StockLocation} */
    private function parents(InventoryReorderPolicy $policy, ClinicBranch $branch, bool $active = true): array
    {
        $item = InventoryItem::where('clinic_id', $policy->clinic_id)->lockForUpdate()->find($policy->item_id);
        if (! $item || ($active && ! $item->is_active)) {
            throw ValidationException::withMessages(['item_id' => __('Choose an active item in this clinic.')]);
        }
        $location = StockLocation::where('clinic_id', $policy->clinic_id)->where('branch_id', $branch->id)
            ->lockForUpdate()->find($policy->stock_location_id);
        if (! $location || ($active && $location->status !== StockLocationStatus::Active)) {
            throw ValidationException::withMessages(['stock_location_id' => __('Choose an active stock location in this branch.')]);
        }

        return [$item, $location];
    }

    private function quantities(InventoryReorderPolicy $policy, InventoryItem $item, array $data): void
    {
        $precision = min(4, MeasurementUnit::findOrFail($item->base_unit_code)->precision);
        foreach (InventoryReorderPolicy::QUANTITIES as $field) {
            $quantity = BigDecimal::of((string) $data[$field]);
            if ($quantity->strippedOfTrailingZeros()->getScale() > $precision) {
                throw ValidationException::withMessages([$field => __('This unit allows up to :places decimal places.', ['places' => $precision])]);
            }
            // SQLite NUMERIC affinity uses binary floating point for non-integers.
            // Reject values that cannot round-trip through SQLite and the model's decimal cast.
            if (DB::getDriverName() === 'sqlite' && ! $quantity->isEqualTo(BigDecimal::of((string) (float) $data[$field]))) {
                throw ValidationException::withMessages([$field => __('This quantity cannot be stored accurately.')]);
            }
            $policy->{$field} = (string) $quantity->toScale(4);
        }
    }

    private function checkConflict(InventoryReorderPolicy $policy): void
    {
        $same = InventoryReorderPolicy::withTrashed()->where('clinic_id', $policy->clinic_id)
            ->where('item_id', $policy->item_id)->where('stock_location_id', $policy->stock_location_id);
        if ($policy->exists) {
            $same->whereKeyNot($policy->id);
        }
        if ($same->exists()) {
            $this->duplicate();
        }
    }

    private function duplicate(): never
    {
        throw ValidationException::withMessages(['stock_location_id' => __('A reorder policy already exists for this item and location, including archived policies.')]);
    }

    private function save(InventoryReorderPolicy $policy): void
    {
        if (! $policy->save()) {
            throw new RuntimeException('Reorder policy write cancelled.');
        }
    }

    private function record(User $actor, InventoryReorderPolicy $policy, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.reorder_policy_'.$event, 'inventory_reorder_policy', $policy->id, $actor, clinicId: $policy->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
