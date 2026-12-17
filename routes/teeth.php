<?php

use App\Http\Controllers\Platform\Teeth\ToothController;
use App\Http\Controllers\Platform\Teeth\ToothTranslationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::get('/platform/master-data/teeth', [ToothController::class, 'index'])
    ->middleware(['auth', 'can:'.Permission::VIEW_TEETH])
    ->name('platform.master-data.teeth.index');

Route::prefix('/platform/master-data/teeth/{tooth}/translations/{locale}')
    ->name('platform.master-data.teeth.translations.')
    ->where(['tooth' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
    ->middleware(['auth', 'can:'.Permission::VIEW_TEETH, 'can:'.Permission::MANAGE_TOOTH_TRANSLATIONS])
    ->group(function () {
        Route::put('/', [ToothTranslationController::class, 'update'])->name('update');
        Route::delete('/', [ToothTranslationController::class, 'destroy'])->name('destroy');
    });
