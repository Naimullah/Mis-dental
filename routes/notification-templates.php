<?php

use App\Http\Controllers\Clinic\Management\NotificationTemplateController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/notification-templates')
    ->name('clinic.notification-templates.')
    ->where(['clinic' => '[0-9]+', 'template' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'clinic.permission:'.Permission::VIEW_NOTIFICATION_TEMPLATES])
    ->controller(NotificationTemplateController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'write')->name('create');
        Route::put('/{template}', 'write')->name('update');
        Route::delete('/{template}', 'write')->name('archive');
        Route::patch('/{template}/restore', 'write')->name('restore');
    });
