<?php

$ownerId = trim(
    (string) env('ROLE_PERMISSION_OWNER_ID', '')
);

return [
    'local_full_platform_admin_ids' => env('APP_ENV') === 'local'
        ? array_map('intval', array_filter(explode(',', (string) env('LOCAL_FULL_PLATFORM_ADMIN_IDS', env('LOCAL_FULL_PLATFORM_ADMIN_ID', '')))))
        : [],

    'owner_user_id' => preg_match('/\A[1-9][0-9]*\z/', $ownerId) === 1
            ? (int) $ownerId
            : null,

    'approval_expiry_minutes' => 10,

    // Checklist editing of custom role permissions without owner approval (RolePermissionEditor).
    // On in the local environment; elsewhere set ROLE_PERMISSION_DIRECT_EDIT=true to opt in.
    'direct_edit' => env('APP_ENV') === 'local' ? (bool) env('ROLE_PERMISSION_DIRECT_EDIT', true) : (bool) env('ROLE_PERMISSION_DIRECT_EDIT', false),
];
