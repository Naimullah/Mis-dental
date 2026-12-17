<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\SubscriptionPlanStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SavePlanEntitlementRequest;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\PlanEntitlementQuery;
use App\Services\PlanEntitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PlanEntitlementController extends Controller
{
    public function index(Request $request, SubscriptionPlan $plan, PlanEntitlementQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/subscription-plans/entitlements/index', [
            'plan' => $plan->only(['id', 'code', 'name']),
            'entitlements' => $query->paginate($plan, $filters),
            'filters' => $filters,
            'features' => (object) config('plan_features'),
            'canManage' => $plan->status === SubscriptionPlanStatus::Draft
                && $request->user()->can(Permission::MANAGE_PLAN_ENTITLEMENTS),
        ]);
    }

    public function update(SavePlanEntitlementRequest $request, SubscriptionPlan $plan, PlanEntitlements $service): RedirectResponse
    {
        $limit = $request->validated('limit_value');
        $service->save($request->user(), $plan, $request->validated('feature_code'), $request->boolean('enabled'),
            $limit === null ? null : (int) $limit);

        return back();
    }
}
