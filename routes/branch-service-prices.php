<?php

use App\Http\Controllers\Clinic\BranchServicePriceController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/service-prices')->name('clinic.branch-service-prices.')
    ->middleware(['auth','branch.permission:'.Permission::VIEW_BRANCH_SERVICE_PRICES])->group(function (): void {
        Route::get('/',[BranchServicePriceController::class,'index'])->name('index');
        Route::post('/',[BranchServicePriceController::class,'store'])->middleware('branch.permission:'.Permission::CREATE_BRANCH_SERVICE_PRICES)->name('store');
        Route::put('/{price}',[BranchServicePriceController::class,'update'])->whereNumber('price')->middleware('branch.permission:'.Permission::UPDATE_BRANCH_SERVICE_PRICES)->name('update');
    });
