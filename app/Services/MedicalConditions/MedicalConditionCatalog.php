<?php

namespace App\Services\MedicalConditions;

use App\Http\Requests\MedicalConditions\MedicalConditionRequest;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MedicalConditionCatalog
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $input */
    public function save(User $actor, ?int $id, array $input): MedicalCondition
    {
        Gate::forUser($actor)->authorize($id === null ? 'create' : 'update', MedicalCondition::class);

        try {
            return DB::transaction(function () use ($actor, $id, $input) {
                $data = Validator::make(MedicalConditionRequest::normalize($input),
                    MedicalConditionRequest::constraints($id === null))->validate();
                $row = $id === null ? new MedicalCondition : MedicalCondition::lockForUpdate()->findOrFail($id);
                $row->fill($data);
                if (($row->is_active || ($row->exists && $row->isDirty('name')))
                    && (config('medical-conditions.reviewed_labels', [])[$row->code] ?? null) !== $row->name) {
                    throw ValidationException::withMessages(['name' => __('This code and label require clinical review.')]);
                }
                if (! $row->isDirty()) {
                    return $row;
                }
                if (! $row->save()) {
                    throw new \RuntimeException('Medical condition save failed.');
                }
                $this->record($actor, $row, $id === null ? 'created' : 'updated');

                return $row;
            }, 3);
        } catch (QueryException $error) {
            if ($id === null && str_contains($error->getMessage(), 'Medical condition identity already exists')) {
                throw ValidationException::withMessages(['code' => __('This code is already reserved.')]);
            }
            throw $error;
        }
    }

    public function archive(User $actor, int $id): void
    {
        Gate::forUser($actor)->authorize('delete', MedicalCondition::class);
        DB::transaction(function () use ($actor, $id): void {
            $row = MedicalCondition::lockForUpdate()->findOrFail($id);
            if ($row->is_active || in_array($row->code, MedicalCondition::PROTECTED_CODES, true)) {
                throw ValidationException::withMessages(['condition' => __('Active or protected conditions cannot be archived.')]);
            }
            foreach (['medical_condition_translations' => 'condition_id', 'patient_medical_conditions' => 'medical_condition_id'] as $table => $column) {
                if (Schema::hasTable($table) && (! Schema::hasColumn($table, $column)
                    || DB::table($table)->where($column, $id)->when(
                        Schema::hasColumn($table, 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'),
                    )->exists())) {
                    throw ValidationException::withMessages(['condition' => __('This condition may still be in use.')]);
                }
            }
            if (! $row->delete()) {
                throw new \RuntimeException('Archive failed.');
            }
            $this->record($actor, $row, 'archived');
        }, 3);
    }

    public function restore(User $actor, int $id): void
    {
        Gate::forUser($actor)->authorize('restore', MedicalCondition::class);
        DB::transaction(function () use ($actor, $id): void {
            $row = MedicalCondition::onlyTrashed()->lockForUpdate()->findOrFail($id);
            if ($row->is_active || MedicalCondition::withTrashed()->where('code', $row->code)->whereKeyNot($id)->exists()) {
                throw ValidationException::withMessages(['condition' => __('This condition cannot be restored.')]);
            }
            if (! $row->restore()) {
                throw new \RuntimeException('Restore failed.');
            }
            $this->record($actor, $row, 'restored');
        }, 3);
    }

    private function record(User $actor, MedicalCondition $row, string $action): void
    {
        $this->audit->record('medical_condition.'.$action, 'medical_condition', $row->getKey(), $actor);
    }
}
