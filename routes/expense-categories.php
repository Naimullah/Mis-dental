<?php

use App\Http\Controllers\Clinic\Management\ExpenseCategoryController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 115, clinic portal. Every query is limited to the clinic in the URL. No delete route.
Route::prefix('clinic/{clinic}/expense-categories')
    ->name('clinic.expense-categories.')
    ->where(['clinic' => '[0-9]+', 'category' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_EXPENSE_CATEGORIES])
    ->controller(ExpenseCategoryController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_EXPENSE_CATEGORIES)->name('store');
        Route::put('/{category}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_EXPENSE_CATEGORIES)->name('update');
        Route::patch('/{category}/status', 'status')->middleware('clinic.permission:'.Permission::UPDATE_EXPENSE_CATEGORIES)->name('status');
    });
