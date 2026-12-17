<?php

use App\Http\Controllers\Clinic\ConsentTemplates\ConsentTemplateController;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/consent-templates')->name('clinic.consent-templates.')
    ->middleware(['auth', 'cache.headers:private;no_store'])
    ->where(['clinic' => '[0-9]+', 'template' => '[0-9]+'])
    ->controller(ConsentTemplateController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{template}', 'update')->name('update');
        Route::delete('/{template}', 'destroy')->name('destroy');
        Route::patch('/{template}/restore', 'restore')->name('restore');
    });
