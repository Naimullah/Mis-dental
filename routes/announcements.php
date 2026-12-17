<?php

use App\Http\Controllers\Announcements\AnnouncementFeedController;
use App\Http\Controllers\Platform\Announcements\AnnouncementController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// P05.04/P05.05 internal announcements. Not public website posts. No delete: posts are archived.
Route::get('announcements', AnnouncementFeedController::class)->middleware('auth')->name('announcements');

Route::prefix('platform/tenants/clinics/{clinic}/announcements')
    ->name('platform.tenants.clinics.announcements.')
    ->middleware(['auth', 'can:'.Permission::VIEW_ANNOUNCEMENTS])
    ->where(['clinic' => '[0-9]+', 'announcement' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
    ->group(function () {
        Route::get('/', [AnnouncementController::class, 'index'])->name('index');
        Route::get('/{announcement}/translations', [AnnouncementController::class, 'translations'])->name('translations.index');

        Route::middleware('can:'.Permission::MANAGE_ANNOUNCEMENTS)->group(function () {
            Route::post('/', [AnnouncementController::class, 'store'])->name('store');
            Route::put('/{announcement}', [AnnouncementController::class, 'update'])->name('update');
            Route::patch('/{announcement}/publish', [AnnouncementController::class, 'publish'])->name('publish');
            Route::patch('/{announcement}/archive', [AnnouncementController::class, 'archive'])->name('archive');
            Route::put('/{announcement}/translations/{locale}', [AnnouncementController::class, 'saveTranslation'])->name('translations.save');
            Route::delete('/{announcement}/translations/{locale}', [AnnouncementController::class, 'removeTranslation'])->name('translations.remove');
        });
    });
