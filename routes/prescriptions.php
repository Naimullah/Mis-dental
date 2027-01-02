<?php

use App\Http\Controllers\Clinic\Prescriptions\PrescriptionController;
use App\Http\Controllers\Clinic\Prescriptions\PrescriptionItemController;
use App\Http\Controllers\Clinic\Prescriptions\PrescriptionSafetyReviewController as Reviews;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/prescriptions')->name('clinic.prescriptions.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'prescription' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_PRESCRIPTIONS])
    ->controller(PrescriptionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{prescription}', 'show')->name('show');
        Route::get('/{prescription}/items', [PrescriptionItemController::class, 'index'])->name('items.index');
        Route::post('/{prescription}/items', [PrescriptionItemController::class, 'write'])->name('items.create');
        Route::put('/{prescription}/items/{item}', [PrescriptionItemController::class, 'write'])->whereNumber('item')->name('items.update');
        Route::get('/{prescription}/safety-reviews', [Reviews::class, 'index'])->name('safety-reviews.index');
        Route::post('/{prescription}/safety-reviews', [Reviews::class, 'write'])->name('safety-reviews.create');
        Route::post('/{prescription}/safety-reviews/complete', [Reviews::class, 'write'])->name('safety-reviews.complete');
        Route::patch('/{prescription}/safety-reviews/{review}/resolve', [Reviews::class, 'write'])->whereNumber('review')->name('safety-reviews.resolve');
        Route::patch('/{prescription}/safety-reviews/{review}/override', [Reviews::class, 'write'])->whereNumber('review')->name('safety-reviews.override');
        Route::post('/', 'write')->name('create');
        Route::put('/{prescription}', 'write')->name('update');
        Route::patch('/{prescription}/sign', 'write')->name('sign');
        Route::patch('/{prescription}/cancel-draft', 'write')->name('cancel-draft');
        Route::patch('/{prescription}/cancel-signed', 'write')->name('cancel-signed');
        Route::post('/{prescription}/print', 'write')->name('print');
    });
