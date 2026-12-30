<?php

namespace App\Services\Inventory;

use App\Enums\BranchStatus;
use App\Enums\StockLocationStatus;
use App\Enums\StockTransferStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryReorderPolicy;
use App\Models\Inventory\StockLocation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class StockLocations
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array{name:string,location_type:string,code?:string} $data */
    public function create(User $actor, Clinic $clinic, ClinicBranch $branch, array $data): StockLocation
    {
        $this->assertBranch($clinic, $branch);
        try {
            return DB::transaction(function () use ($actor, $clinic, $branch, $data): StockLocation {
                $location = new StockLocation([...$data, 'clinic_id' => $clinic->id, 'branch_id' => $branch->id]);
                $location->forceFill(['clinic_id' => $clinic->id, 'branch_id' => $branch->id]);
                $location->save();
                $this->record($actor, $clinic, 'created', $location, ['code' => [null, $location->code], 'name' => [null, $location->name], 'location_type' => [null, $location->location_type], 'status' => [null, 'active']]);

                return $location;
            });
        } catch (UniqueConstraintViolationException) {
            $this->codeTaken();
        }
    }

    /** @param array{name:string,location_type:string} $data */
    public function update(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, array $data): StockLocation
    {
        $this->assertBranch($clinic, $branch);

        return DB::transaction(function () use ($actor, $clinic, $branch, $id, $data): StockLocation {
            $location = $this->scope($clinic, $branch)->lockForUpdate()->findOrFail($id);
            $before = ['name' => $location->name, 'location_type' => $location->location_type];
            $location->fill($data)->save();
            $this->record($actor, $clinic, 'updated', $location, ['name' => [$before['name'], $location->name], 'location_type' => [$before['location_type'], $location->location_type]]);

            return $location;
        });
    }

    public function setStatus(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, StockLocationStatus $to): void
    {
        $this->assertBranch($clinic, $branch);
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $to): void {
            $location = $this->scope($clinic, $branch)->lockForUpdate()->findOrFail($id);
            $from = $location->status;
            $valid = ($from === StockLocationStatus::Active && $to === StockLocationStatus::Inactive)
                || ($from === StockLocationStatus::Inactive && $to === StockLocationStatus::Active);
            if (! $valid) {
                throw ValidationException::withMessages(['status' => __('This stock location status change is not allowed.')]);
            }
            if ($to === StockLocationStatus::Inactive && Schema::hasTable('inventory_lot_locations')
                && DB::table('inventory_lot_locations')->where('clinic_id', $clinic->id)->where('stock_location_id', $id)->exists()) {
                throw ValidationException::withMessages(['status' => __('Remove lot assignments before deactivating this location.')]);
            }
            if ($to === StockLocationStatus::Inactive && Schema::hasTable('stock_transfers')
                && DB::table('stock_transfers')->where('clinic_id', $clinic->id)->whereNull('deleted_at')
                    ->whereIn('status', StockTransferStatus::open())
                    ->where(fn ($ends) => $ends->where('from_location_id', $id)->orWhere('to_location_id', $id))->exists()) {
                throw ValidationException::withMessages(['status' => __('Finish or cancel the stock transfers of this location first.')]);
            }
            if ($to === StockLocationStatus::Inactive && Schema::hasTable('goods_receipt_items')
                && DB::table('goods_receipt_items as g')->join('goods_receipts as r', 'r.id', '=', 'g.goods_receipt_id')
                    ->where('g.clinic_id', $clinic->id)->where('r.clinic_id', $clinic->id)
                    ->where('g.stock_location_id', $id)->where('r.status', 'draft')->exists()) {
                throw ValidationException::withMessages(['status' => __('Remove the draft receipt lines of this location first.')]);
            }
            $location->status = $to;
            $location->save();
            $this->record($actor, $clinic, $to === StockLocationStatus::Inactive ? 'deactivated' : 'activated', $location, ['status' => [$from->value, $to->value]]);
        });
    }

    public function archive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->assertBranch($clinic, $branch);
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $location = $this->scope($clinic, $branch)->lockForUpdate()->findOrFail($id);
            if ($location->status !== StockLocationStatus::Inactive) {
                throw ValidationException::withMessages(['status' => __('Deactivate the stock location before archiving it.')]);
            }
            if (InventoryReorderPolicy::where('clinic_id', $clinic->id)->where('stock_location_id', $id)->exists()) {
                throw ValidationException::withMessages(['status' => __('Archive the reorder policies first.')]);
            }
            $location->delete();
            $this->record($actor, $clinic, 'archived', $location, ['deleted_at' => [null, now()->toISOString()]]);
        });
    }

    public function restore(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->assertBranch($clinic, $branch);
        try {
            DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
                $location = $this->scope($clinic, $branch)->onlyTrashed()->lockForUpdate()->findOrFail($id);
                $deletedAt = $location->deleted_at?->toISOString();
                $location->restore();
                $this->record($actor, $clinic, 'restored', $location, ['deleted_at' => [$deletedAt, null]]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->codeTaken();
        }
    }

    private function scope(Clinic $clinic, ClinicBranch $branch)
    {
        return StockLocation::query()->where('clinic_id', $clinic->id)->where('branch_id', $branch->id);
    }

    private function assertBranch(Clinic $clinic, ClinicBranch $branch): void
    {
        abort_unless((int) $branch->clinic_id === (int) $clinic->id && $branch->status === BranchStatus::Active, 404);
    }

    /** @param array<string, array{0:string|null,1:string|null}> $changes */
    private function record(User $actor, Clinic $clinic, string $action, StockLocation $location, array $changes): void
    {
        $log = $this->audit->record('stock_location.'.$action, 'stock_location', $location->id, $actor, clinicId: $clinic->id);
        $this->audit->recordChanges($log, $changes);
    }

    private function codeTaken(): never
    {
        throw ValidationException::withMessages(['code' => __('This code is already in use in this clinic, including archived locations.')]);
    }
}
