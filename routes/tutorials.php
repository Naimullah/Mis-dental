<?php

use App\Http\Controllers\Platform\Tutorials\TutorialProgressController;
use App\Http\Controllers\Platform\Tutorials\TutorialStepController;
use App\Http\Controllers\Tutorials\GettingStartedController;
use Illuminate\Support\Facades\Route;

// P05.02. The policy checks view and action permissions on the server.
Route::prefix('platform/tenants/tutorial-steps')
    ->name('platform.tenants.tutorial-steps.')
    ->middleware(['auth', 'cache.headers:private;no_store'])
    ->group(function () {
        Route::get('/', [TutorialStepController::class, 'index'])->name('index');
        Route::post('/', [TutorialStepController::class, 'store'])->name('store');
        Route::put('/{stepCode}', [TutorialStepController::class, 'updateSettings'])
            ->where('stepCode', '[a-z][a-z0-9_.]{1,39}')->name('update');
        Route::put('/{stepCode}/languages/{localeCode}', [TutorialStepController::class, 'saveLanguage'])
            ->where(['stepCode' => '[a-z][a-z0-9_.]{1,39}', 'localeCode' => '[A-Za-z0-9-]{1,20}'])->name('languages.update');
        Route::patch('/{stepCode}/archive', [TutorialStepController::class, 'archive'])
            ->where('stepCode', '[a-z][a-z0-9_.]{1,39}')->name('archive');
        Route::patch('/{stepCode}/restore', [TutorialStepController::class, 'restore'])
            ->where('stepCode', '[a-z][a-z0-9_.]{1,39}')->name('restore');
    });

Route::prefix('platform/tenants/tutorial-progress')->name('platform.tenants.tutorial-progress.')
    ->middleware(['auth', 'cache.headers:private;no_store'])->controller(TutorialProgressController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::patch('/{progress}', 'update')->whereNumber('progress')->name('update');
        Route::patch('/{progress}/archive', 'archive')->whereNumber('progress')->name('archive');
        Route::patch('/{progress}/restore', 'restore')->whereNumber('progress')->name('restore');
    });

// Personal platform checklist.
Route::middleware('auth')->group(function () {
    Route::get('getting-started', [GettingStartedController::class, 'index'])->name('getting-started');
    Route::post('getting-started/{stepCode}/complete', [GettingStartedController::class, 'complete'])
        ->where('stepCode', '[a-z][a-z0-9_.]{1,39}')->name('getting-started.complete');
    Route::delete('getting-started/{stepCode}/complete', [GettingStartedController::class, 'uncomplete'])
        ->where('stepCode', '[a-z][a-z0-9_.]{1,39}')->name('getting-started.uncomplete');
});
