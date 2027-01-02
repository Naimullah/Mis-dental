<?php

namespace App\Services\Medicines;

use App\Models\Medicines\Medicine;
use App\Models\Users\User;
use App\Policies\MedicinePolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class MedicineCatalog
{
    public function __construct(private readonly MedicinePolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function change(User $actor, string $action, ?int $id, array $data): Medicine
    {
        try {
            return DB::transaction(function () use ($actor, $action, $id, $data): Medicine {
                abort_unless($action !== 'view' && $this->policy->allows($actor, $action), 403);
                $row = match ($action) {
                    'create' => new Medicine,
                    'restore' => Medicine::onlyTrashed()->lockForUpdate()->findOrFail($id),
                    default => Medicine::lockForUpdate()->findOrFail($id),
                };
                if ($action === 'create') {
                    $row->code = $data['code'];
                }
                if (in_array($action, ['create', 'restore'], true) &&
                    Medicine::withTrashed()->where('code', $row->code)->when($row->exists, fn ($q) => $q->whereKeyNot($row->id))->exists()) {
                    $this->reserved();
                }
                $before = $row->getRawOriginal();
                if ($action === 'delete' || $action === 'restore') {
                    $this->checkRetention($row, $action);
                    $saved = $action === 'delete' ? $row->delete() : $row->restore();
                } else {
                    $row->generic_name = $data['generic_name'];
                    $row->is_active = (bool) $data['is_active'];
                    if (! $row->isDirty()) {
                        return $row;
                    }
                    $saved = $row->save();
                }
                if (! $saved) {
                    throw new RuntimeException('Medicine change failed.');
                }
                $eventName = match ($action) {
                    'create' => 'created', 'update' => 'updated', 'delete' => 'deleted', 'restore' => 'restored',
                    default => abort(403),
                };
                $event = $this->audit->record('medicine.'.$eventName, 'medicine', $row->id, $actor);
                $changes = [];
                foreach (['code', 'generic_name', 'is_active', 'deleted_at'] as $field) {
                    $old = $before[$field] ?? null;
                    $value = $row->getAttributes()[$field] ?? null;
                    $changes[$field] = [$old === null ? null : (string) $old, $value === null ? null : (string) (is_bool($value) ? (int) $value : $value)];
                }
                $this->audit->recordChanges($event, $changes);

                return $row;
            }, 3);
        } catch (QueryException $error) {
            if ($action === 'create' && (str_contains($error->getMessage(), 'Medicine identity already reserved')
                || str_contains($error->getMessage(), 'UNIQUE constraint failed: medicines.code'))) {
                $this->reserved();
            }
            throw $error;
        }
    }

    private function checkRetention(Medicine $row, string $action): void
    {
        if ($row->is_active || in_array($row->code, config()->array('medicines.protected_codes'), true)) {
            throw ValidationException::withMessages(['medicine' => __('Only inactive, unprotected medicines can be archived or restored.')]);
        }
        if ($action === 'delete' && (! Schema::hasColumns('medicine_ingredients', ['medicine_id', 'ingredient_id', 'deleted_at'])
            || DB::table('medicine_ingredients')->where('medicine_id', $row->id)->whereNull('deleted_at')->exists())) {
            throw ValidationException::withMessages(['medicine' => __('This medicine may still be in use.')]);
        }
    }

    private function reserved(): never
    {
        throw ValidationException::withMessages(['code' => __('This code is already reserved.')]);
    }
}
