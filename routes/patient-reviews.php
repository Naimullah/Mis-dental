<?php

use App\Http\Controllers\Portal\PatientReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'cache.headers:private;no_store'])->controller(PatientReviewController::class)
    ->where(array_fill_keys(['clinic', 'branch', 'patient', 'review'], '[1-9][0-9]{0,17}'))
    ->group(function (): void {
        Route::prefix('portal/clinics/{clinic}/patients/{patient}/branches/{branch}/reviews')
            ->name('portal.patient-reviews.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('/{review}', 'detail')->name('detail');
                Route::post('/', 'change')->name('create');
                Route::put('/{review}', 'change')->name('update');
                Route::patch('/{review}/delete', 'change')->name('delete');
                Route::patch('/{review}/restore', 'change')->name('restore');
            });

        Route::prefix('clinics/{clinic}/branches/{branch}/patient-reviews')
            ->name('clinic.patient-reviews.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('/{review}', 'detail')->name('detail');
                Route::patch('/{review}/publish', 'change')->name('publish');
                Route::patch('/{review}/reject', 'change')->name('reject');
                Route::patch('/{review}/unpublish', 'change')->name('unpublish');
            });
    });
