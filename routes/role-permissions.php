<?php

use App\Http\Controllers\Platform\Permissions\AdministratorBaselineController;
use App\Http\Controllers\Platform\Permissions\RolePermissionController;
use App\Http\Middleware\AuditRefusedRolePermissionWrites;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/security/administrator-baseline')
    ->name('platform.security.administrator-baseline.')
    ->middleware(['auth', 'verified', 'can:platform.role-permissions.manage', 'cache.headers:private;no_store'])
    ->group(function (): void {
        Route::get('/', [AdministratorBaselineController::class, 'show'])->name('show');
        Route::post('/', [AdministratorBaselineController::class, 'store'])->name('store');
        Route::post('/{batch}/approve', [AdministratorBaselineController::class, 'approve'])->whereUuid('batch')->name('approve');
        Route::post('/{batch}/execute', [AdministratorBaselineController::class, 'execute'])->whereUuid('batch')->name('execute');
    });

Route::prefix('platform/security/role-permissions')
    ->name('platform.security.role-permissions.')
    ->middleware([AuditRefusedRolePermissionWrites::class, 'auth', 'verified', 'can:platform.role-permissions.manage'])
    ->group(function (): void {
        Route::get('/', [RolePermissionController::class, 'index'])->middleware('cache.headers:no_store')->name('index');
        Route::post('/', [RolePermissionController::class, 'store'])->name('store');
        Route::post('/{change}/approve', [RolePermissionController::class, 'approve'])->whereNumber('change')->name('approve');
        Route::post('/{change}/execute', [RolePermissionController::class, 'execute'])->whereNumber('change')->name('execute');
    });
