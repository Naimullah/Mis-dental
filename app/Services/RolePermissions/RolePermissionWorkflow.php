<?php

namespace App\Services\RolePermissions;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

final class RolePermissionWorkflow
{
    public function __construct(private readonly RolePermissionScopeGuard $scope) {}

    public function lockOwner(User $actor): User
    {
        // SQLite ignores FOR UPDATE. Start with a write to acquire its writer lock
        // before taking a snapshot of the request or association state.
        if (DB::getDriverName() === 'sqlite') {
            $this->requests()->where('id', 0)->update(['status' => DB::raw('status')]);
        }

        $owner = User::query()->lockForUpdate()->find($actor->id);
        abort_unless($owner instanceof User, 403);
        Gate::forUser($owner)->authorize('platform.role-permissions.manage');

        return $owner;
    }

    public function requests(): Builder
    {
        return DB::table('role_permission_change_requests');
    }

    public function activeRequests(): Builder
    {
        return $this->requests()
            ->whereIn('status', ['pending', 'approved'])
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now()->format('Y-m-d H:i:s'));
    }

    public function assignments(int $role, int $permission): Builder
    {
        return DB::table('role_permissions')->where('role_id', $role)->where('permission_id', $permission);
    }

    /** @return array{Role, Permission} */
    public function targets(int $roleId, int $permissionId): array
    {
        $role = Role::query()->lockForUpdate()->find($roleId);
        $permission = Permission::query()->lockForUpdate()->find($permissionId);
        $this->scope->assertAllowed($role, $permission);
        if ($role === null || $permission === null) {
            throw new RuntimeException('Permission change targets are missing.');
        }

        return [$role, $permission];
    }

    public function assertApplicable(string $operation, int $role, int $permission): void
    {
        if ($this->assignments($role, $permission)->exists() !== ($operation === 'revoke')) {
            throw ValidationException::withMessages(['permission_id' => __('The current permission assignment has changed.')]);
        }
    }

    public function change(int $id, User $owner, string $status, ?string $operation = null): stdClass
    {
        $row = $this->requests()->where('id', $id)->lockForUpdate()->first();
        if ($row === null || (int) $row->requested_by !== $owner->id || $row->status !== $status
            || $row->consumed_at !== null || ! in_array($row->operation, ['assign', 'revoke'], true)
            || ($operation !== null && $row->operation !== $operation)) {
            throw ValidationException::withMessages(['request' => __('The permission request is no longer available for this action.')]);
        }
        if ($row->expires_at <= now()->format('Y-m-d H:i:s')) {
            throw ExpiredRolePermissionRequest::withMessages(['request' => __('The permission request is no longer available for this action.')]);
        }

        return $row;
    }

    public function seal(stdClass $row, Permission $permission): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('A signing key is required for role permission changes.');
        }

        return hash_hmac('sha256', json_encode([
            'role-permission-change-v1', (int) $row->id, (int) $row->role_id, (int) $row->permission_id,
            $permission->code, $permission->sensitivity->value, $row->operation, (int) $row->requested_by,
            $row->reason, $row->created_at, $row->expires_at, $row->status,
            $row->approved_by === null ? null : (int) $row->approved_by,
            $row->approved_at, $row->owner_password_verified_at, $row->owner_mfa_verified_at, $row->consumed_at,
        ], JSON_THROW_ON_ERROR), $key);
    }

    public function assertSealed(stdClass $row, Permission $permission): void
    {
        if (! hash_equals($row->request_hash, $this->seal($row, $permission))) {
            throw ValidationException::withMessages(['request' => __('The permission request could not be verified. Create a new request.')]);
        }
    }
}
