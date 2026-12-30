<?php

use App\Http\Controllers\Platform\ExchangeRates\ExchangeRateController;
use Illuminate\Support\Facades\Route;

Route::get('clinic/{clinic}/exchange-rates', [ExchangeRateController::class, 'clinicIndex'])
    ->middleware('auth')->whereNumber('clinic')->name('clinic.exchange-rates.index');

// Table 145. Every route needs the view permission and the service checks the action. There is no delete route.
Route::prefix('platform/master-data/exchange-rates')->name('platform.master-data.exchange-rates.')
    ->middleware(['auth', 'can:platform.exchange_rates.view'])->controller(ExchangeRateController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{rate}', 'update')->whereNumber('rate')->name('update');
        Route::patch('/{rate}/archive', 'archive')->whereNumber('rate')->name('archive');
        Route::patch('/{rate}/restore', 'restore')->whereNumber('rate')->name('restore');
    });
