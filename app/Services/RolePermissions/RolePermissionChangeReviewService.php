<?php

namespace App\Services\RolePermissions;

use Illuminate\Support\Facades\DB;
use stdClass;

final class RolePermissionChangeReviewService
{
    public function __construct(private readonly RolePermissionOwnerAuthorizer $owner) {}

    /** @return array<string, mixed> */
    public function review(int $requestId): array
    {
        $owner = $this->owner->authorize();
        $row = DB::table('role_permission_change_requests as changes')
            ->join('roles', 'roles.id', '=', 'changes.role_id')
            ->join('permissions', 'permissions.id', '=', 'changes.permission_id')
            ->where('changes.id', $requestId)->where('changes.requested_by', $owner->id)
            ->where('roles.scope', 'platform')->whereNull('roles.clinic_id')
            ->where('permissions.code', 'like', 'platform.%')->first([
                'changes.id', 'changes.role_id', 'changes.permission_id', 'changes.operation',
                'changes.reason', 'changes.requested_by', 'changes.approved_by', 'changes.status',
                'changes.expires_at', 'changes.consumed_at', 'roles.code as role_code', 'roles.name as role_name',
                'permissions.code as permission_code', 'permissions.sensitivity',
            ]);
        abort_unless($row instanceof stdClass, 404);

        $current = DB::table('role_permissions')->where('role_id', $row->role_id)
            ->where('permission_id', $row->permission_id)->exists();
        $expected = $row->operation === 'assign';
        $expired = $row->expires_at <= now()->format('Y-m-d H:i:s');

        return [
            ...(array) $row,
            'current' => $current,
            'expected' => $expected,
            'additions' => ! $current && $expected ? [$row->permission_code] : [],
            'removals' => $current && ! $expected ? [$row->permission_code] : [],
            'expired' => $expired,
        ];
    }
}
