<?php

namespace App\Services\RolePermissions;

use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class RolePermissionAssignmentService
{
    public function __construct(
        private readonly RolePermissionOwnerAuthorizer $owner,
        private readonly RolePermissionWorkflow $workflow,
        private readonly AuditTrail $audit,
    ) {}

    public function executeApprovedAssignment(int $requestId): void
    {
        $this->execute($requestId, 'assign');
    }

    public function executeApprovedRevocation(int $requestId): void
    {
        $this->execute($requestId, 'revoke');
    }

    private function execute(int $requestId, string $operation): void
    {
        $actor = $this->owner->authorize();

        DB::transaction(function () use ($actor, $requestId, $operation): void {
            $owner = $this->workflow->lockOwner($actor);
            $row = $this->workflow->change($requestId, $owner, 'approved', $operation);
            [$role, $permission] = $this->workflow->targets((int) $row->role_id, (int) $row->permission_id);
            $this->workflow->assertSealed($row, $permission);

            $now = now()->format('Y-m-d H:i:s');
            if ((int) $row->approved_by !== $owner->id || $row->approved_at === null
                || $row->approved_at !== $row->owner_password_verified_at
                || $row->approved_at < $row->created_at || $row->approved_at > $now
                || $row->approved_at >= $row->expires_at) {
                throw ValidationException::withMessages(['request' => __('Valid owner approval is required.')]);
            }
            $this->workflow->assertApplicable($operation, $role->id, $permission->id);
            $updated = $this->workflow->requests()->where('id', $requestId)->where('status', 'approved')
                ->where('request_hash', $row->request_hash)->whereNull('consumed_at')->where('expires_at', '>', $now)
                ->update(['status' => 'consumed', 'consumed_at' => $now, 'updated_at' => $now]);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['request' => __('The permission approval can no longer be used.')]);
            }

            $grant = $operation === 'assign';
            $changed = $grant
                ? DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id])
                : $this->workflow->assignments($role->id, $permission->id)->delete() === 1;
            if (! $changed || ! DB::table('role_permission_change_audits')->insert([
                'change_request_id' => $requestId, 'role_id' => $role->id, 'permission_id' => $permission->id,
                'performed_by' => $owner->id, 'operation' => $operation, 'was_assigned' => ! $grant,
                'is_assigned' => $grant, 'created_at' => $now,
            ])) {
                throw new RuntimeException('The permission change or its audit could not be recorded.');
            }

            $this->audit->record($grant ? 'permission.granted' : 'permission.revoked',
                'role_permission', "{$role->id}:{$permission->id}", $owner);
        }, 3);
    }
}
