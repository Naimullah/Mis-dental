<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\SubscriptionPlanStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveSubscriptionPlanPriceRequest;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\SubscriptionPlanPriceQuery;
use App\Services\SubscriptionPlanPrices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** P04.02 prices of one subscription plan. */
class SubscriptionPlanPriceController extends Controller
{
    public function index(Request $request, SubscriptionPlan $plan, SubscriptionPlanPriceQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/subscription-plans/prices', [
            'plan' => $plan->only(['id', 'code', 'name', 'status']),
            'filters' => $filters,
            'prices' => $query->paginate($plan, $filters),
            'countries' => DB::table('countries')->orderBy('english_name')->get(['iso2', 'english_name', 'is_active']),
            'currencies' => DB::table('currencies')->orderBy('code')->get(['code', 'is_active']),
            'periods' => SubscriptionPlanPrices::PERIODS,
            'today' => SubscriptionPlanPrices::today(),
            'canManage' => $request->user()->can(Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES),
            'isRetired' => $plan->status === SubscriptionPlanStatus::Retired,
        ]);
    }

    public function store(SaveSubscriptionPlanPriceRequest $request, SubscriptionPlan $plan, SubscriptionPlanPrices $prices): RedirectResponse
    {
        $prices->create($request->user(), $plan, $request->validated());

        return back();
    }

    public function update(SaveSubscriptionPlanPriceRequest $request, SubscriptionPlan $plan, int $price, SubscriptionPlanPrices $prices): RedirectResponse
    {
        $prices->update($request->user(), $plan, $price, $request->validated());

        return back();
    }

    public function end(Request $request, SubscriptionPlan $plan, int $price, SubscriptionPlanPrices $prices): RedirectResponse
    {
        $input = $request->validate(['effective_to' => ['required', 'date_format:Y-m-d'], 'amount' => ['missing']]);
        $prices->end($request->user(), $plan, $price, $input['effective_to']);

        return back();
    }

    public function destroy(Request $request, SubscriptionPlan $plan, int $price, SubscriptionPlanPrices $prices): RedirectResponse
    {
        $prices->remove($request->user(), $plan, $price);

        return back();
    }

    public function restore(Request $request, SubscriptionPlan $plan, int $price, SubscriptionPlanPrices $prices): RedirectResponse
    {
        $prices->restore($request->user(), $plan, $price);

        return back();
    }
}
