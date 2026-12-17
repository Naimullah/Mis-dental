<?php

use App\Http\Controllers\Platform\Teeth\ToothNumberMappingController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// S03.04 Tooth number mappings. Read-only: no write routes exist because the rows are
// maintained by migrations only.
Route::get('/platform/master-data/tooth-number-mappings', [ToothNumberMappingController::class, 'index'])
    ->middleware(['auth', 'can:'.Permission::VIEW_TEETH])
    ->name('platform.master-data.tooth-number-mappings.index');
