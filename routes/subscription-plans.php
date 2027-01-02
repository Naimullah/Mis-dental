<?php

use App\Http\Controllers\Platform\Subscriptions\PlanEntitlementController;
use App\Http\Controllers\Platform\Subscriptions\SubscriptionPlanController;
use App\Http\Controllers\Platform\Subscriptions\SubscriptionPlanPriceController;
use App\Http\Controllers\Platform\Subscriptions\SubscriptionPlanTranslationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/subscription-plans')
    ->name('platform.subscription-plans.')
    ->middleware(['auth', 'can:'.Permission::VIEW_SUBSCRIPTION_PLANS])
    ->group(function () {
        Route::get('/', [SubscriptionPlanController::class, 'index'])->name('index');
        Route::prefix('/{plan}/entitlements')->name('entitlements.')->where(['plan' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_PLAN_ENTITLEMENTS)
            ->group(function () {
                Route::get('/', [PlanEntitlementController::class, 'index'])->name('index');
                Route::put('/', [PlanEntitlementController::class, 'update'])
                    ->middleware('can:'.Permission::MANAGE_PLAN_ENTITLEMENTS)->name('update');
            });
        Route::post('/', [SubscriptionPlanController::class, 'store'])
            ->middleware('can:'.Permission::EDIT_SUBSCRIPTION_PLANS)->name('store');
        Route::put('/{plan}', [SubscriptionPlanController::class, 'update'])->whereNumber('plan')
            ->middleware('can:'.Permission::EDIT_SUBSCRIPTION_PLANS)->name('update');
        Route::patch('/{plan}/status', [SubscriptionPlanController::class, 'changeStatus'])->whereNumber('plan')
            ->middleware('can:'.Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS)->name('status.update');
    });

// P04.02 prices of one plan. Started prices are history, so only unstarted ones can be removed.
Route::prefix('platform/subscription-plans/{plan}/prices')
    ->name('platform.subscription-plans.prices.')
    ->where(['plan' => '[0-9]+', 'price' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_SUBSCRIPTION_PLAN_PRICES])
    ->group(function () {
        Route::get('/', [SubscriptionPlanPriceController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES)->group(function () {
            Route::post('/', [SubscriptionPlanPriceController::class, 'store'])->name('store');
            Route::put('/{price}', [SubscriptionPlanPriceController::class, 'update'])->name('update');
            Route::patch('/{price}/end', [SubscriptionPlanPriceController::class, 'end'])->name('end');
            Route::patch('/{price}/restore', [SubscriptionPlanPriceController::class, 'restore'])->name('restore');
            Route::delete('/{price}', [SubscriptionPlanPriceController::class, 'destroy'])->name('destroy');
        });
    });

// P04.07 translations of one plan: one row per language, replaced by PUT and removed by DELETE.
Route::prefix('platform/subscription-plans/{plan}/translations')
    ->name('platform.subscription-plans.translations.')
    ->where(['plan' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
    ->middleware(['auth', 'can:'.Permission::VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS])
    ->group(function () {
        Route::get('/', [SubscriptionPlanTranslationController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS)->group(function () {
            Route::put('/{locale}', [SubscriptionPlanTranslationController::class, 'update'])->name('update');
            Route::delete('/{locale}', [SubscriptionPlanTranslationController::class, 'destroy'])->name('destroy');
        });
    });
