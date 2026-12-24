<?php

use App\Http\Controllers\Platform\PublicHolidays\PublicHolidayController;
use Illuminate\Support\Facades\Route;

// Table 093. Every route needs the view permission; writes need their own (create, update, confirm, cancel; reopen
// needs update). Exports follow view. The platform owner or a role grant only: the open-access switch never applies.
Route::prefix('platform/master-data/public-holidays')
    ->name('platform.master-data.public-holidays.')
    ->middleware(['auth', 'can:platform.public_holidays.view'])
    ->group(function () {
        Route::get('/', [PublicHolidayController::class, 'index'])->name('index');
        Route::post('/', [PublicHolidayController::class, 'store'])->middleware('can:platform.public_holidays.create')->name('store');
        Route::get('/export/xlsx', [PublicHolidayController::class, 'exportXlsx'])->name('export.xlsx');
        Route::get('/export/pdf', [PublicHolidayController::class, 'exportPdf'])->name('export.pdf');
        Route::put('/{holiday}', [PublicHolidayController::class, 'update'])->whereNumber('holiday')->middleware('can:platform.public_holidays.update')->name('update');
        Route::patch('/{holiday}/confirm', [PublicHolidayController::class, 'confirm'])->whereNumber('holiday')->middleware('can:platform.public_holidays.confirm')->name('confirm');
        Route::patch('/{holiday}/cancel', [PublicHolidayController::class, 'cancel'])->whereNumber('holiday')->middleware('can:platform.public_holidays.cancel')->name('cancel');
        Route::patch('/{holiday}/reopen', [PublicHolidayController::class, 'reopen'])->whereNumber('holiday')->middleware('can:platform.public_holidays.update')->name('reopen');
    });
