<?php

return [
    'local_admin_password' => env('SEED_LOCAL_ADMIN_PASSWORD'),
    'clinic_code' => env('SEED_ADMIN_CLINIC_CODE'),
    'branch_code' => env('SEED_ADMIN_BRANCH_CODE'),
    'platform_admin' => [
        'email' => env('SEED_PLATFORM_ADMIN_EMAIL', 'platform.admin@example.test'),
        'password' => env('SEED_PLATFORM_ADMIN_PASSWORD'),
    ],
    // Shared password for the per-role demo logins (DemoRoleUsersSeeder). Local/testing only.
    'demo_users_password' => env('SEED_DEMO_USERS_PASSWORD'),
    'clinic_admin' => [
        'name' => env('SEED_CLINIC_ADMIN_NAME', 'Clinic Super Administrator'),
        'username' => env('SEED_CLINIC_ADMIN_USERNAME', 'clinic_admin'),
        'email' => env('SEED_CLINIC_ADMIN_EMAIL', 'clinic.admin@example.test'),
        'password' => env('SEED_CLINIC_ADMIN_PASSWORD'),
    ],
    'clinic_sub_admin' => [
        'email' => env('SEED_CLINIC_SUB_ADMIN_EMAIL', 'clinic.subadmin@example.test'),
        'password' => env('SEED_CLINIC_SUB_ADMIN_PASSWORD'),
    ],
];
