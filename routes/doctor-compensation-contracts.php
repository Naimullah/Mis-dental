<?php

use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/doctor-compensation-contracts')->name('clinic.doctor-compensation-contracts.')
    ->middleware(['auth','clinic.permission:'.Permission::VIEW_DOCTOR_COMPENSATION_CONTRACTS])->group(function (): void {
        Route::get('/', fn () => abort(501))->name('index');
        Route::post('/', fn () => abort(501))->middleware('clinic.permission:'.Permission::CREATE_DOCTOR_COMPENSATION_CONTRACTS)->name('create');
        Route::put('/{contract}', fn () => abort(501))->whereNumber('contract')->middleware('clinic.permission:'.Permission::UPDATE_DOCTOR_COMPENSATION_CONTRACTS)->name('update');
    });
