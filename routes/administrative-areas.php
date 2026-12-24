<?php

use App\Http\Controllers\Platform\AdministrativeAreas\AdministrativeAreaController;
use Illuminate\Support\Facades\Route;

// All area actions require catalog view access, including parent lookup and exports.
Route::prefix('platform/master-data/administrative-areas')
    ->name('platform.master-data.administrative-areas.')
    ->middleware(['auth', 'can:platform.administrative_areas.view'])
    ->group(function () {
        Route::get('/', [AdministrativeAreaController::class, 'index'])->name('index');
        Route::post('/', [AdministrativeAreaController::class, 'store'])->name('store');
        Route::get('/parents', [AdministrativeAreaController::class, 'parents'])->name('parents');
        Route::get('/export/xlsx', [AdministrativeAreaController::class, 'exportXlsx'])->middleware('can:platform.administrative_areas.export')->name('export.xlsx');
        Route::get('/export/pdf', [AdministrativeAreaController::class, 'exportPdf'])->middleware('can:platform.administrative_areas.export')->name('export.pdf');
        Route::put('/{area}', [AdministrativeAreaController::class, 'update'])->whereNumber('area')->name('update');
        Route::patch('/{area}/status', [AdministrativeAreaController::class, 'updateStatus'])->whereNumber('area')->middleware('can:platform.administrative_areas.update')->name('status.update');
        Route::put('/{area}/translations', [AdministrativeAreaController::class, 'updateTranslations'])->whereNumber('area')->middleware('can:platform.administrative_areas.update')->name('translations.update');
        Route::patch('/{area}/archive', [AdministrativeAreaController::class, 'archive'])->whereNumber('area')->name('archive');
        Route::patch('/{area}/restore', [AdministrativeAreaController::class, 'restore'])->whereNumber('area')->name('restore');
    });
