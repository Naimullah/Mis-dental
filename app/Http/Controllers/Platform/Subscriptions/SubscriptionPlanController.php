<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\SubscriptionPlanStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangeSubscriptionPlanStatusRequest;
use App\Http\Requests\SaveSubscriptionPlanRequest;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\SubscriptionPlanQuery;
use App\Services\SubscriptionPlans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SubscriptionPlanController extends Controller
{
    public function index(Request $request, SubscriptionPlanQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/subscription-plans/index', [
            'filters' => $filters,
            'plans' => $query->paginate($filters),
            'canViewEntitlements' => $request->user()->can(Permission::VIEW_PLAN_ENTITLEMENTS),
            'canEdit' => $request->user()->can(Permission::EDIT_SUBSCRIPTION_PLANS),
            'canViewTranslations' => $request->user()->can(Permission::VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS),
            'canViewPrices' => $request->user()->can(Permission::VIEW_SUBSCRIPTION_PLAN_PRICES),
            'canChangeStatus' => $request->user()->can(Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS),
        ]);
    }

    public function store(SaveSubscriptionPlanRequest $request, SubscriptionPlans $plans): RedirectResponse
    {
        $plans->create($request->user(), $request->validated('code'), $request->validated('name'));

        return back();
    }

    public function update(SaveSubscriptionPlanRequest $request, SubscriptionPlan $plan, SubscriptionPlans $plans): RedirectResponse
    {
        $plans->rename($request->user(), $plan, $request->validated('name'));

        return back();
    }

    public function changeStatus(ChangeSubscriptionPlanStatusRequest $request, SubscriptionPlan $plan, SubscriptionPlans $plans): RedirectResponse
    {
        $plans->changeStatus($request->user(), $plan, SubscriptionPlanStatus::from($request->validated('status')));

        return back();
    }
}
