<?php

namespace App\Services\Roles;

use App\Concerns\RoleValidationRules;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditTrail;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * P03.04 custom roles: create and rename. System roles are read-only here, and only active
 * platform users may act. A custom role is either a platform role or belongs to one clinic;
 * a clinic-scope user can never create or change a role.
 */
class RoleService
{
    use RoleValidationRules;

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): Role
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $input): Role {
            $input = $this->normalizeRoleInput($input);
            $forClinic = ($input['scope'] ?? null) === 'clinic';
            $clinicId = $forClinic && is_numeric($input['clinic_id'] ?? null) ? (int) $input['clinic_id'] : null;
            $attributes = Validator::make($input, [
                'scope' => ['required', 'string', Rule::in(Role::SCOPES)],
                // A clinic role may not reuse a shared code, nor one of the same clinic.
                'code' => [...$this->roleCodeRules(), Rule::unique('roles', 'code')->whereNull('clinic_id'),
                    ...($clinicId === null ? [] : [Rule::unique('roles', 'code')->where('clinic_id', $clinicId)])],
                'name' => $this->roleNameRules(),
                'clinic_id' => $forClinic
                    ? ['required', 'integer', Rule::exists('clinics', 'id')->where(fn ($clinic) => $clinic->where('status', '<>', 'closed'))]
                    : ['prohibited'],
                'is_system' => ['prohibited'],
            ], $this->roleMessages())->validate();

            $role = new Role;
            $role->code = $attributes['code'];
            $role->name = $attributes['name'];
            $role->scope = $attributes['scope'];
            $role->clinic_id = $clinicId;
            $role->is_system = false;
            $this->save($role);
            $this->audit($actor, $role, 'created');

            return $role;
        });
    }

    /** @param array<string, mixed> $input */
    public function rename(User $actor, int $id, array $input): Role
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $id, $input): Role {
            $role = Role::query()->lockForUpdate()->findOrFail($id);

            if ($role->is_system) {
                throw ValidationException::withMessages(['name' => __('System roles cannot be changed.')]);
            }

            if ($role->clinic_id !== null && DB::table('clinics')->where('id', $role->clinic_id)->where('status', 'closed')->exists()) {
                throw ValidationException::withMessages(['name' => __('A closed clinic cannot be changed.')]);
            }

            $attributes = Validator::make($this->normalizeRoleInput($input), [
                'name' => $this->roleNameRules(),
                'code' => ['missing'],
                'scope' => ['missing'],
                'clinic_id' => ['missing'],
                'is_system' => ['missing'],
            ])->validate();

            if ($role->name === $attributes['name']) {
                return $role;
            }

            $role->name = $attributes['name'];
            $this->save($role);
            $this->audit($actor, $role, 'renamed');

            return $role;
        });
    }

    private function assertPlatformActor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->scope === 'platform', 403);
    }

    /** @param Closure(): Role $operation */
    private function write(Closure $operation): Role
    {
        try {
            return DB::transaction($operation);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }
    }

    private function save(Role $role): void
    {
        if (! $role->save()) {
            throw new RuntimeException('The role write was cancelled.');
        }
    }

    private function audit(User $actor, Role $role, string $action): void
    {
        app(AuditTrail::class)->record('role.'.$action, 'role', $role->id, $actor);
    }
}
