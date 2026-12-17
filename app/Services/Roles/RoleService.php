<?php

namespace App\Services\Roles;

use App\Concerns\RoleValidationRules;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
        return $this->write($actor, Permission::CREATE_ROLES, null, function (User $actor) use ($input): Role {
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
            $this->audit($actor, $role, 'created', null);

            return $role;
        });
    }

    /** @param array<string, mixed> $input */
    public function rename(User $actor, int $id, array $input): Role
    {
        return $this->write($actor, Permission::UPDATE_ROLES, $id, function (User $actor) use ($id, $input): Role {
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

            $previousName = $role->name;
            $role->name = $attributes['name'];
            $this->save($role);
            $this->audit($actor, $role, 'renamed', $previousName);

            return $role;
        });
    }

    /** @param Closure(User): Role $operation */
    private function write(User $actor, string $ability, ?int $roleId, Closure $operation): Role
    {
        try {
            return DB::transaction(function () use ($actor, $ability, $operation): Role {
                $current = User::query()->lockForUpdate()->find($actor->getKey());
                if ($current !== null) {
                    app(PlatformAccess::class)->forget($current);
                }
                abort_unless($current !== null && Gate::forUser($current)->allows($ability), 403);

                return $operation($current);
            });
        } catch (UniqueConstraintViolationException) {
            app(RoleWriteAudit::class)->refused($actor, $roleId, 'duplicate_code');
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        } catch (ValidationException $exception) {
            $role = $roleId === null ? null : Role::query()->find($roleId);
            $reason = match (true) {
                $role?->is_system === true => 'protected_system_role',
                $roleId !== null && array_intersect(Role::LOCKED, array_keys($exception->errors())) !== [] => 'immutable_identifier',
                default => 'invalid_role_input',
            };
            app(RoleWriteAudit::class)->refused($actor, $roleId, $reason, $role?->clinic_id);
            throw $exception;
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 403) {
                app(RoleWriteAudit::class)->refused($actor, $roleId, 'unauthorized');
            }
            throw $exception;
        }
    }

    private function save(Role $role): void
    {
        if (! $role->save()) {
            throw new RuntimeException('The role write was cancelled.');
        }
    }

    private function audit(User $actor, Role $role, string $action, ?string $previousName): void
    {
        $trail = app(AuditTrail::class);
        $id = $trail->record('role.'.$action, 'role', $role->id, $actor, clinicId: $role->clinic_id);
        if (Schema::hasTable('audit_log_changes')) {
            $changes = ['name' => [$previousName, $role->name]];
            if ($action === 'created') {
                $changes += [
                    'code' => [null, $role->code],
                    'scope' => [null, $role->scope],
                    'clinic_id' => [null, $role->clinic_id === null ? null : (string) $role->clinic_id],
                ];
            }
            $trail->recordChanges($id, $changes);
        }
    }
}
