<?php

namespace App\Services\Inventory;

use App\Enums\SupplierStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\Supplier;
use App\Models\Users\User;
use App\Policies\SupplierPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class Suppliers
{
    public function __construct(private SupplierPolicy $policy, private AuditTrail $audit) {}

    public function create(User $actor, Clinic $clinic, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');
        DB::transaction(function () use ($actor, $clinic, $data): void {
            $this->checkCountry($data['country_code']);
            $supplier = new Supplier($data);
            $supplier->clinic_id = $clinic->id;
            $supplier->supplier_code = $data['supplier_code'];
            $this->save($supplier);
            $this->record($actor, $supplier, 'created');
        });
    }

    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $supplier = $this->locked($clinic, $id);
            if ($data['country_code'] !== $supplier->country_code) {
                $this->checkCountry($data['country_code']);
            }
            $supplier->fill($data);
            if ($supplier->isDirty()) {
                $this->save($supplier);
                $this->record($actor, $supplier, 'updated');
            }
        });
    }

    public function transition(User $actor, Clinic $clinic, int $id, string $action): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $action): void {
            $supplier = $this->locked($clinic, $id);
            $from = $supplier->status;
            $to = $from->transition($action);
            if (! $to) {
                throw ValidationException::withMessages(['status' => __('This supplier status change is not allowed.')]);
            }
            $supplier->status = $to;
            $this->save($supplier);
            $event = match ($action) {
                'block' => 'blocked',
                'unblock' => 'unblocked',
                'deactivate' => 'deactivated',
                'activate' => 'activated',
            };
            $log = $this->record($actor, $supplier, $event);
            $this->audit->recordChanges($log, ['status' => [$from->value, $to->value]]);
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $supplier = $this->locked($clinic, $id);
            if ($supplier->status !== SupplierStatus::Inactive) {
                throw ValidationException::withMessages(['status' => __('Deactivate the supplier before archiving it.')]);
            }
            if (in_array($id, config('suppliers.held_ids'), true)
                || in_array($supplier->supplier_code, config("suppliers.protected_codes.{$clinic->id}", []), true)
                || $this->hasDependencies($supplier)) {
                throw ValidationException::withMessages(['status' => __('This supplier is protected or in use.')]);
            }
            if (! $supplier->delete()) {
                throw new \RuntimeException('Supplier archive cancelled.');
            }
            $this->record($actor, $supplier, 'archived');
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $supplier = Supplier::onlyTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            $this->checkCountry($supplier->country_code);
            if (Supplier::withTrashed()->where('clinic_id', $clinic->id)->whereKeyNot($id)
                ->where('supplier_code', $supplier->supplier_code)->exists()) {
                $this->duplicate();
            }
            if (! $supplier->restore()) {
                throw new \RuntimeException('Supplier restore cancelled.');
            }
            $this->record($actor, $supplier, 'restored');
        });
    }

    private function locked(Clinic $clinic, int $id): Supplier
    {
        return Supplier::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function hasDependencies(Supplier $supplier): bool
    {
        foreach (['expenses', 'dental_laboratories', 'purchase_orders', 'goods_receipts', 'supplier_invoices'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('clinic_id', $supplier->clinic_id)
                ->where('supplier_id', $supplier->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function checkCountry(string $code): void
    {
        if (! DB::table('countries')->where(['iso2' => $code, 'is_active' => true])->sharedLock()->first()) {
            throw ValidationException::withMessages(['country_code' => __('Choose an active country.')]);
        }
    }

    private function save(Supplier $supplier): void
    {
        // A database exception can contain bound contact values. Never report the original SQL.
        try {
            if (! $supplier->save()) {
                throw new \RuntimeException('Supplier write cancelled.');
            }
        } catch (UniqueConstraintViolationException) {
            $this->duplicate();
        } catch (QueryException) {
            throw new \RuntimeException('Supplier write failed.');
        }
    }

    private function duplicate(): never
    {
        throw ValidationException::withMessages(['supplier_code' => __('This supplier code is already reserved in this clinic.')]);
    }

    private function record(User $actor, Supplier $supplier, string $event): string
    {
        return $this->audit->record('clinic.supplier_'.$event, 'supplier', $supplier->id, $actor, clinicId: $supplier->clinic_id);
    }
}
