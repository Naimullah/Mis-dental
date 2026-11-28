<?php

namespace App\Services\RolePermissions;

use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class RolePermissionApprovalService
{
    public function __construct(
        private readonly RolePermissionOwnerAuthorizer $owner,
        private readonly RolePermissionWorkflow $workflow,
        private readonly AuditTrail $audit,
    ) {}

    public function approve(int $requestId, #[SensitiveParameter] string $password): void
    {
        $actor = $this->owner->confirmPassword($password);

        DB::transaction(function () use ($actor, $requestId): void {
            $owner = $this->workflow->lockOwner($actor);
            abort_unless(hash_equals($actor->password, $owner->password), 403);
            $row = $this->workflow->change($requestId, $owner, 'pending');
            [, $permission] = $this->workflow->targets((int) $row->role_id, (int) $row->permission_id);
            $this->workflow->assertSealed($row, $permission);
            $this->workflow->assertApplicable($row->operation, (int) $row->role_id, (int) $row->permission_id);

            $now = now()->format('Y-m-d H:i:s');
            $approved = [
                'status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => $now,
                'owner_password_verified_at' => $now, 'updated_at' => $now,
            ];
            $sealed = $this->workflow->seal((object) array_replace((array) $row, $approved), $permission);
            $updated = $this->workflow->requests()->where('id', $requestId)->where('status', 'pending')
                ->where('request_hash', $row->request_hash)->where('expires_at', '>', $now)->update([...$approved, 'request_hash' => $sealed]);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['request' => __('The permission approval is no longer available.')]);
            }
            $this->audit->record('permission.approved', 'role_permission_request', $requestId, $owner);
        }, 3);
    }
}
