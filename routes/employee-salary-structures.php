<?php

use App\Http\Controllers\Clinic\Management\EmployeeSalaryStructureController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/employee-salary-structures')
    ->where(['clinic' => '[0-9]+', 'salary' => '[0-9]+'])
    ->name('clinic.salary-structures.')
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_EMPLOYEE_SALARY_STRUCTURES])
    ->controller(EmployeeSalaryStructureController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'write')->name('create');
        Route::put('/{salary}', 'write')->name('update');
        Route::patch('/{salary}/approve', 'write')->name('approve');
        Route::delete('/{salary}', 'write')->name('delete');
        Route::patch('/{salary}/restore', 'write')->name('restore');
    });
