<?php

use App\Http\Controllers\Platform\Localization\CountryLocaleController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 089 country languages. Platform permissions (the owner or a role grant, never the open-access switch): view to
// list, create to link a language, update to set or clear the default and to remove a link. The service checks them again.
Route::middleware(['auth', 'cache.headers:private;no_store'])->group(function (): void {
    Route::get('platform/master-data/country-languages', [CountryLocaleController::class, 'index'])
        ->middleware('can:'.Permission::VIEW_COUNTRY_LOCALES)->name('platform.master-data.country-languages.index');

    Route::prefix('platform/master-data/countries/{country}/locales')
        ->name('platform.master-data.country-locales.')
        ->where(['country' => '[A-Z]{2}', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
        ->group(function (): void {
            Route::post('/', [CountryLocaleController::class, 'store'])->middleware('can:'.Permission::CREATE_COUNTRY_LOCALES)->name('store');
            Route::patch('/{locale}/default', [CountryLocaleController::class, 'updateDefault'])->middleware('can:'.Permission::UPDATE_COUNTRY_LOCALES)->name('default.update');
            Route::delete('/{locale}', [CountryLocaleController::class, 'destroy'])->middleware('can:'.Permission::UPDATE_COUNTRY_LOCALES)->name('destroy');
        });
});
