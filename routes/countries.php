<?php

use App\Http\Controllers\Platform\Countries\CountryController;
use App\Http\Controllers\Platform\Localization\CatalogTranslationController;
use Illuminate\Support\Facades\Route;

// Read access alone never authorizes downloads.
Route::prefix('platform/master-data/countries')
    ->name('platform.master-data.countries.')
    ->middleware(['auth', 'can:manage-master-data'])
    ->group(function () {
        Route::get('/', [CountryController::class, 'index'])->name('index');
        Route::middleware('can:platform.countries.export')->group(function () {
            Route::get('/export/xlsx', [CountryController::class, 'exportXlsx'])->name('export.xlsx');
            Route::get('/export/pdf', [CountryController::class, 'exportPdf'])->name('export.pdf');
        });

        Route::middleware('can:manage-countries')->group(function () {
            Route::put('/{country}/translations', [CatalogTranslationController::class, 'country'])
                ->where('country', '[A-Z]{2}')->name('translations.update');
            Route::post('/', [CountryController::class, 'store'])->name('store');
            Route::put('/{country}', [CountryController::class, 'update'])
                ->where('country', '[A-Z]{2}')->name('update');
            Route::patch('/{country}/status', [CountryController::class, 'updateStatus'])
                ->where('country', '[A-Z]{2}')->name('status.update');
        });
    });
