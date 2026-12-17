<?php

use App\Http\Controllers\Platform\Roles\UserRoleController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/security/user-roles')
    ->name('platform.security.user-roles.')
    ->middleware(['auth', 'can:'.Permission::MANAGE_USER_ROLES])
    ->group(function (): void {
        Route::get('/', [UserRoleController::class, 'index'])->name('index');
        Route::post('/', [UserRoleController::class, 'store'])->name('store');
        Route::delete('/', [UserRoleController::class, 'destroy'])->name('destroy');
    });
