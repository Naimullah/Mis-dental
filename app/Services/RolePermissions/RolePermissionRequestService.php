<?php

namespace App\Services\RolePermissions;

use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RolePermissionRequestService
{
    public function __construct(
        private readonly RolePermissionOwnerAuthorizer $owner,
        private readonly RolePermissionWorkflow $workflow,
        private readonly AuditTrail $audit,
    ) {}

    public function requestAssignment(int $roleId, int $permissionId, string $reason): int
    {
        return $this->requestChange('assign', $roleId, $permissionId, $reason);
    }

    public function requestRevocation(int $roleId, int $permissionId, string $reason): int
    {
        return $this->requestChange('revoke', $roleId, $permissionId, $reason);
    }

    private function requestChange(string $operation, int $roleId, int $permissionId, string $reason): int
    {
        $actor = $this->owner->authorize();
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:10', 'max:1000', SafeText::rule()]])->validate();
        $minutes = config('role-permissions.approval_expiry_minutes');
        if (! is_int($minutes) || $minutes < 1 || $minutes > 60) {
            throw new RuntimeException('Invalid approval expiration configuration.');
        }

        return DB::transaction(function () use ($actor, $operation, $roleId, $permissionId, $reason, $minutes): int {
            $owner = $this->workflow->lockOwner($actor);
            [, $permission] = $this->workflow->targets($roleId, $permissionId);
            $this->workflow->assertApplicable($operation, $roleId, $permissionId);
            $now = now();
            if ($this->workflow->requests()->where('role_id', $roleId)->where('permission_id', $permissionId)
                ->whereIn('status', ['pending', 'approved'])->whereNull('consumed_at')->where('expires_at', '>', $now)->exists()) {
                throw ValidationException::withMessages(['request' => __('An active permission change request already exists.')]);
            }

            $id = $this->workflow->requests()->insertGetId([
                'role_id' => $roleId, 'permission_id' => $permissionId, 'operation' => $operation,
                'requested_by' => $owner->id, 'status' => 'pending', 'reason' => $reason,
                'request_hash' => bin2hex(random_bytes(32)), 'expires_at' => $now->copy()->addMinutes($minutes),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = $this->workflow->change($id, $owner, 'pending');
            $this->workflow->requests()->where('id', $id)->update(['request_hash' => $this->workflow->seal($row, $permission)]);
            $this->audit->record($operation === 'assign' ? 'permission.grant_requested' : 'permission.revocation_requested',
                'role_permission_request', $id, $owner);

            return $id;
        }, 3);
    }
}
