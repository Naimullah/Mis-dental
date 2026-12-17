<?php

use App\Http\Controllers\Platform\Teeth\ToothNumberingSystemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// S03.03 Tooth numbering systems. No create or delete routes: the catalog is fixed by the
// mapping code, and systems are switched off instead.
Route::prefix('platform/master-data/tooth-numbering-systems')
    ->name('platform.master-data.tooth-numbering-systems.')
    ->middleware('auth')
    ->group(function () {
        Route::get('/', [ToothNumberingSystemController::class, 'index'])
            ->middleware('can:'.Permission::VIEW_TOOTH_NUMBERING)->name('index');

        Route::prefix('/{system}/translations/{locale}')
            ->name('translations.')
            ->where(['system' => '[a-z][a-z0-9_]{0,31}', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
            ->middleware(['can:'.Permission::VIEW_TOOTH_NUMBERING, 'can:'.Permission::MANAGE_TOOTH_NUMBERING_TRANSLATIONS])
            ->group(function () {
                Route::put('/', [ToothNumberingSystemController::class, 'saveTranslation'])->name('update');
                Route::delete('/', [ToothNumberingSystemController::class, 'removeTranslation'])->name('destroy');
            });

        Route::middleware('can:'.Permission::MANAGE_TOOTH_NUMBERING)->group(function () {
            Route::put('/{code}', [ToothNumberingSystemController::class, 'update'])
                ->where('code', '[a-z][a-z0-9_]{0,31}')->name('update');
            Route::patch('/{code}/status', [ToothNumberingSystemController::class, 'updateStatus'])
                ->where('code', '[a-z][a-z0-9_]{0,31}')->name('status.update');
        });
    });
