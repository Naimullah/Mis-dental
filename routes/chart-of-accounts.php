<?php

use App\Http\Controllers\Clinic\Finance\ChartOfAccountController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/chart-of-accounts')->name('clinic.chart-of-accounts.')
    ->middleware(['auth','clinic.permission:'.Permission::VIEW_CHART_OF_ACCOUNTS])->group(function (): void {
        Route::get('/',[ChartOfAccountController::class,'index'])->name('index');
        Route::post('/',[ChartOfAccountController::class,'store'])->middleware('clinic.permission:'.Permission::CREATE_CHART_OF_ACCOUNTS)->name('store');
        Route::put('/{account}',[ChartOfAccountController::class,'update'])->whereNumber('account')->middleware('clinic.permission:'.Permission::UPDATE_CHART_OF_ACCOUNTS)->name('update');
        Route::patch('/{account}/archive',[ChartOfAccountController::class,'archive'])->whereNumber('account')->middleware('clinic.permission:'.Permission::UPDATE_CHART_OF_ACCOUNTS)->name('archive');
        Route::patch('/{account}/restore',[ChartOfAccountController::class,'restore'])->whereNumber('account')->middleware('clinic.permission:'.Permission::UPDATE_CHART_OF_ACCOUNTS)->name('restore');
    });
