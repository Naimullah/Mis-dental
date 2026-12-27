<?php

use App\Http\Controllers\Clinic\Management\LaboratoryCaseController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the matching permission.
// No delete route: a case is moved along named actions and kept.
Route::prefix('clinics/{clinic}/branches/{branch}/laboratory-cases')->name('clinic.laboratory-cases.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'case' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_LABORATORY_CASES])
    ->controller(LaboratoryCaseController::class)->group(function (): void {
        $create = 'branch.permission:'.Permission::CREATE_LABORATORY_CASES;
        $update = 'branch.permission:'.Permission::UPDATE_LABORATORY_CASES;

        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::post('/', 'store')->middleware($create)->name('store');
        Route::put('/{case}', 'update')->middleware($update)->name('update');
        foreach (['send', 'receive', 'fit', 'cancel'] as $action) {
            Route::patch("/{case}/{$action}", 'act')->defaults('action', $action)->middleware($update)->name($action);
        }
        Route::post('/{case}/remake', 'remake')->middleware([$create, $update])->name('remake');
    });
