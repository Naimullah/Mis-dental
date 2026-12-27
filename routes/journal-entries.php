<?php

use App\Http\Controllers\Clinic\Finance\JournalEntryController;
use Illuminate\Support\Facades\Route;

// No clinic.permission middleware: it admits administrators only, and branch users may use this page.
// JournalEntryPolicy decides per branch. There is no delete route.
Route::prefix('clinic/{clinic}/journal-entries')->name('clinic.journal-entries.')
    ->where(['clinic' => '[0-9]+', 'entry' => '[0-9]+'])
    ->middleware('auth')
    ->controller(JournalEntryController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{entry}', 'update')->name('update');
        Route::post('/{entry}/void', 'voidDraft')->name('void');
        Route::post('/{entry}/post', 'post')->name('post');
        Route::post('/{entry}/reverse', 'reverse')->name('reverse');
    });
