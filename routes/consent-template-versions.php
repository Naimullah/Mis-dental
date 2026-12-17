<?php

use App\Http\Controllers\Clinic\ConsentTemplates\ConsentTemplateVersionController;
use Illuminate\Support\Facades\Route;

// No update-in-place and no delete: a version is published once and can only be ended.
Route::prefix('clinic/{clinic}/consent-templates/{template}/versions')->name('clinic.consent-templates.versions.')
    ->middleware(['auth', 'cache.headers:private;no_store'])
    ->where(['clinic' => '[0-9]+', 'template' => '[0-9]+', 'version' => '[0-9]+'])
    ->controller(ConsentTemplateVersionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::patch('/{version}/end', 'end')->name('end');
    });
