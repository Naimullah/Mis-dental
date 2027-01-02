<?php

use App\Http\Controllers\Clinic\NotificationDeliveryController;
use App\Models\Permissions\Permission as P;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/notification-deliveries')
    ->name('clinic.notification-deliveries.')
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.P::VIEW_PATIENTS,
        'branch.permission:'.P::VIEW_NOTIFICATION_DELIVERIES])
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'delivery' => '[1-9][0-9]*'])
    ->controller(NotificationDeliveryController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'write')->name('queue');
        Route::patch('/{delivery}/cancel', 'write')->name('cancel');
        Route::patch('/{delivery}/simulate-accept', 'write')->name('accept');
        Route::patch('/{delivery}/simulate-confirm', 'write')->name('confirm');
        Route::patch('/{delivery}/simulate-fail', 'write')->name('fail');
    });
