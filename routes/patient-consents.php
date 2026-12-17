<?php

use App\Http\Controllers\Portal\PatientConsentController;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/clinics/{clinic}/patients/{patient}/consents')
    ->name('portal.patient-consents.')->middleware(['auth', 'cache.headers:private;no_store'])
    ->where(['clinic' => '[1-9][0-9]*', 'patient' => '[1-9][0-9]*', 'consent' => '[1-9][0-9]*'])
    ->controller(PatientConsentController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{consent}/wording', 'wording')->name('wording');
        Route::post('/', 'change')->name('store');
        Route::put('/{consent}', 'change')->name('update');
        Route::patch('/{consent}/give', 'change')->name('give');
        Route::patch('/{consent}/withdraw', 'change')->name('withdraw');
        Route::patch('/{consent}/void', 'change')->name('void');
    });
