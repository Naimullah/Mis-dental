<?php

use App\Http\Controllers\Clinic\ClinicRooms\ClinicRoomController;
use App\Http\Controllers\Clinic\ClinicRooms\ClinicRoomTranslationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the matching permission.
// No delete route: rooms are archived and restored.
Route::prefix('clinics/{clinic}/branches/{branch}/rooms')->name('clinic.rooms.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'room' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_CLINIC_ROOMS])
    ->controller(ClinicRoomController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{room}/edit', [ClinicRoomTranslationController::class, 'edit'])->name('edit');
        Route::prefix('{room}/translations')->name('translations.')->group(function (): void {
            Route::post('/', [ClinicRoomTranslationController::class, 'change'])->name('create');
            Route::put('/', [ClinicRoomTranslationController::class, 'change'])->name('update');
            Route::patch('/archive', [ClinicRoomTranslationController::class, 'change'])->name('archive');
            Route::patch('/restore', [ClinicRoomTranslationController::class, 'change'])->name('restore');
        });
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_CLINIC_ROOMS)->name('store');
        Route::put('/{room}', 'update')->middleware('branch.permission:'.Permission::UPDATE_CLINIC_ROOMS)->name('update');
        Route::patch('/{room}/archive', 'archive')->middleware('branch.permission:'.Permission::ARCHIVE_CLINIC_ROOMS)->name('archive');
        Route::patch('/{room}/restore', 'restore')->middleware('branch.permission:'.Permission::RESTORE_CLINIC_ROOMS)->name('restore');
    });
