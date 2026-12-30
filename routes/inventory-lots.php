<?php

use App\Http\Controllers\Clinic\Management\InventoryLotController;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/inventory-lots')->name('clinic.inventory-lots.')
    ->where(['clinic' => '[0-9]+', 'lot' => '[0-9]+'])
    ->middleware('auth')->controller(InventoryLotController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{lot}', 'update')->name('update');
        Route::delete('/{lot}', 'destroy')->name('destroy');
        Route::post('/{lot}/restore', 'restore')->name('restore');
    });
