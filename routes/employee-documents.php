<?php

use App\Http\Controllers\Platform\Employees\EmployeeDocumentController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 106. Private HR files: every route needs the view permission, writes need manage. Delete archives only.
Route::prefix('platform/tenants/clinics/{clinic}/employees/{employee}/documents')
    ->name('platform.tenants.clinics.employees.documents.')
    ->where(['clinic' => '[0-9]+', 'employee' => '[0-9]+', 'document' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_EMPLOYEE_DOCUMENTS])
    ->group(function () {
        Route::get('/', [EmployeeDocumentController::class, 'index'])->name('index');
        Route::get('/{document}/download', [EmployeeDocumentController::class, 'download'])->name('download');
        Route::middleware('can:'.Permission::MANAGE_EMPLOYEE_DOCUMENTS)->group(function () {
            Route::post('/', [EmployeeDocumentController::class, 'store'])->name('store');
            Route::patch('/{document}', [EmployeeDocumentController::class, 'update'])->name('update');
            Route::delete('/{document}', [EmployeeDocumentController::class, 'destroy'])->name('destroy');
            Route::post('/{document}/restore', [EmployeeDocumentController::class, 'restore'])->name('restore');
        });
    });
