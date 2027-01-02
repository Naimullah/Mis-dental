<?php

use App\Http\Controllers\Platform\Teeth\DentalCatalogController;
use App\Http\Controllers\Platform\Teeth\ToothSurfaceController;
use App\Models\Permissions\Permission as P;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/master-data')->middleware('auth')->name('platform.master-data.')->group(function (): void {
    Route::prefix('tooth-surfaces')->middleware('can:'.P::VIEW_TOOTH_SURFACES)->name('tooth-surfaces.')
        ->controller(ToothSurfaceController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'save')->middleware('can:'.P::CREATE_TOOTH_SURFACES)->name('store');
            Route::put('/{surface}', 'save')->middleware('can:'.P::UPDATE_TOOTH_SURFACES)->name('update');
            Route::match(['put', 'delete'], '/{surface}/translations/{locale}', 'translate')
                ->middleware('can:'.P::MANAGE_SURFACE_TRANSLATIONS)->name('translate');
        });
    Route::controller(DentalCatalogController::class)->group(function (): void {
        Route::post('teeth/complete', 'complete')->middleware(['can:'.P::VIEW_TEETH, 'can:'.P::MANAGE_TEETH])->name('teeth.complete');
        Route::put('teeth/{tooth}/name', 'rename')->middleware(['can:'.P::VIEW_TEETH, 'can:'.P::MANAGE_TEETH])->name('teeth.rename');
        Route::post('tooth-numbering-systems/create', 'system')->middleware(['can:'.P::VIEW_TOOTH_NUMBERING, 'can:'.P::MANAGE_TOOTH_NUMBERING])->name('numbering.create');
        Route::post('tooth-numbering-systems/{system}/mappings', 'map')->middleware(['can:'.P::VIEW_TOOTH_NUMBERING, 'can:'.P::CREATE_TOOTH_MAPPINGS])->name('numbering.map');
    });
});
