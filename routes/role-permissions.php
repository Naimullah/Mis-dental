<?php

use App\Http\Controllers\Platform\RolePermissionController;
use App\Http\Middleware\AuditRefusedRolePermissionWrites;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/security/role-permissions')
    ->name('platform.security.role-permissions.')
    ->middleware([AuditRefusedRolePermissionWrites::class, 'auth', 'verified', 'can:platform.role-permissions.manage'])
    ->group(function (): void {
        Route::get('/', [RolePermissionController::class, 'index'])->middleware('cache.headers:no_store')->name('index');
        Route::post('/', [RolePermissionController::class, 'store'])->name('store');
        Route::post('/{change}/approve', [RolePermissionController::class, 'approve'])->whereNumber('change')->name('approve');
        Route::post('/{change}/execute', [RolePermissionController::class, 'execute'])->whereNumber('change')->name('execute');
    });
