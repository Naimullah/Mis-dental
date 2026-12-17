<?php

use App\Http\Controllers\Platform\Roles\RoleController;
use App\Http\Middleware\AuditRefusedRoleWrites;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// P03.04 Roles. No delete route: roles are kept until role assignments can be checked.
Route::prefix('platform/security/roles')
    ->name('platform.security.roles.')
    ->middleware(['auth'])
    ->group(function () {
        Route::middleware(AuditRefusedRoleWrites::class)->group(function () {
            Route::post('/', [RoleController::class, 'store'])->middleware('can:'.Permission::CREATE_ROLES)->name('store');
            Route::put('/{role}', [RoleController::class, 'update'])->middleware('can:'.Permission::UPDATE_ROLES)->whereNumber('role')->name('update');
            Route::put('/{role}/permissions', [RoleController::class, 'updatePermissions'])->middleware('can:'.Permission::UPDATE_ROLES)->whereNumber('role')->name('permissions.update');
        });

        Route::get('/', [RoleController::class, 'index'])->middleware('can:'.Permission::VIEW_ROLES)->name('index');
        Route::get('/{role}', [RoleController::class, 'show'])->middleware('can:'.Permission::VIEW_ROLES)->whereNumber('role')->name('show');

        Route::middleware('can:'.Permission::MANAGE_ROLES)->group(function () {
            Route::put('/{role}/translations/{locale}', [RoleController::class, 'updateTranslation'])->whereNumber('role')->name('translations.update');
            Route::delete('/{role}/translations/{locale}', [RoleController::class, 'destroyTranslation'])->whereNumber('role')->name('translations.destroy');
        });
    });
