<?php

use App\Http\Controllers\Localization\LocaleController;
use Illuminate\Support\Facades\Route;

Route::post('locale', [LocaleController::class, 'update'])->name('locale.update');
