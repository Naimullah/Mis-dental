<?php

use App\Http\Controllers\Platform\Tutorials\TutorialStepController;
use App\Http\Controllers\Tutorials\GettingStartedController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// P05.02 Tutorial step management. No delete routes: steps are deactivated instead.
Route::prefix('platform/tenants/tutorial-steps')
    ->name('platform.tenants.tutorial-steps.')
    ->middleware(['auth', 'can:'.Permission::MANAGE_TUTORIALS])
    ->group(function () {
        Route::get('/', [TutorialStepController::class, 'index'])->name('index');
        Route::post('/', [TutorialStepController::class, 'store'])->name('store');
        Route::put('/{stepCode}', [TutorialStepController::class, 'updateSettings'])
            ->where('stepCode', '[a-z][a-z0-9_.]{1,59}')->name('update');
        Route::put('/{stepCode}/languages/{localeCode}', [TutorialStepController::class, 'saveLanguage'])
            ->where(['stepCode' => '[a-z][a-z0-9_.]{1,59}', 'localeCode' => '[A-Za-z0-9-]{1,20}'])->name('languages.update');
    });

// P05.02/P05.03 Getting started: every signed-in user sees their steps and ticks their own progress.
Route::middleware('auth')->group(function () {
    Route::get('getting-started', [GettingStartedController::class, 'index'])->name('getting-started');
    Route::post('getting-started/{stepCode}/complete', [GettingStartedController::class, 'complete'])
        ->where('stepCode', '[a-z][a-z0-9_.]{1,59}')->name('getting-started.complete');
    Route::delete('getting-started/{stepCode}/complete', [GettingStartedController::class, 'uncomplete'])
        ->where('stepCode', '[a-z][a-z0-9_.]{1,59}')->name('getting-started.uncomplete');
});
