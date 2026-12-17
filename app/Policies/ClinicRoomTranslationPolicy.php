<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class ClinicRoomTranslationPolicy
{
    public function __construct(private BranchMembershipAccess $access) {}

    public function abilities(User $user, ClinicBranch $branch): array
    {
        $codes = $this->access->permissions($user, $branch);
        if (array_diff([Permission::VIEW_CLINIC_ROOMS, Permission::VIEW_CLINIC_ROOM_TRANSLATIONS], $codes)) {
            return [];
        }

        return array_keys(array_intersect([
            'view' => Permission::VIEW_CLINIC_ROOM_TRANSLATIONS,
            'create' => Permission::CREATE_CLINIC_ROOM_TRANSLATIONS,
            'update' => Permission::UPDATE_CLINIC_ROOM_TRANSLATIONS,
            'archive' => Permission::ARCHIVE_CLINIC_ROOM_TRANSLATIONS,
            'restore' => Permission::RESTORE_CLINIC_ROOM_TRANSLATIONS,
        ], $codes));
    }

    public function authorize(User $user, ClinicBranch $branch, string $action): array
    {
        $allowed = $this->abilities($user, $branch);
        abort_unless(in_array($action, $allowed, true), 403);

        return $allowed;
    }
}
