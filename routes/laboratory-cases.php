<?php

use App\Http\Controllers\Clinic\Management\LaboratoryCaseController;
use App\Http\Controllers\Clinic\Management\LaboratoryCaseEventController;
use App\Http\Controllers\Clinic\Management\LaboratoryCaseItemController;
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

// Lines of one case. "Delete" only marks a line as removed; it can be restored.
Route::prefix('clinics/{clinic}/branches/{branch}/laboratory-cases/{case}/items')->name('clinic.laboratory-case-items.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'case' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_LABORATORY_CASE_ITEMS])
    ->controller(LaboratoryCaseItemController::class)->group(function (): void {
        $create = 'branch.permission:'.Permission::CREATE_LABORATORY_CASE_ITEMS;
        $update = 'branch.permission:'.Permission::UPDATE_LABORATORY_CASE_ITEMS;

        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware($create)->name('store');
        Route::put('/{item}', 'update')->middleware($update)->name('update');
        Route::delete('/{item}', 'destroy')->middleware($update)->name('destroy');
        Route::post('/{item}/restore', 'restore')->middleware($update)->name('restore');
    });

// History of one case: read only. Events are written by the case actions above.
Route::get('clinics/{clinic}/branches/{branch}/laboratory-cases/{case}/history', [LaboratoryCaseEventController::class, 'index'])
    ->name('clinic.laboratory-case-events.index')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'case' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_LABORATORY_CASE_EVENTS]);
