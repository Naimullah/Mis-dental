<?php

namespace App\Services\Genders;

use App\Models\Genders\Gender;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GenderCatalog
{
    public function save(User $actor, ?Gender $gender, array $fields): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_GENDERS);

        try {
            DB::transaction(function () use ($actor, $gender, $fields): void {
                $record = $gender === null ? new Gender : Gender::query()->lockForUpdate()->findOrFail($gender->getKey());
                if ($gender === null) {
                    $record->code = $fields['code'];
                }
                $record->fill($fields);
                if (! $record->isDirty()) {
                    return;
                }
                $action = match (true) {
                    ! $record->exists => 'created',
                    $record->isDirty('is_active') && ! $record->isDirty('english_name') => $record->is_active ? 'activated' : 'deactivated',
                    default => 'updated',
                };
                $record->saveOrFail();
                app(AuditTrail::class)->record('gender.'.$action, 'gender', $record->code, $actor);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($gender !== null) {
                throw $exception;
            }
            throw ValidationException::withMessages(['code' => __('This gender code already exists.')]);
        }
    }
}
