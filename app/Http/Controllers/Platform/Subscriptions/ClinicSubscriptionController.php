<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreClinicSubscriptionRequest;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\ClinicSubscriptionQuery;
use App\Services\ClinicSubscriptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClinicSubscriptionController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicSubscriptionQuery $query): Response
    {
        $filters = $query->filters($request);
        $at = now();
        $coverage = $query->coverage($clinic, $at);
        $manage = $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_CLINIC_SUBSCRIPTIONS);

        return Inertia::render('platform/tenants/clinics/subscriptions/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'clinicSubscriptionsUrl' => route('platform.tenants.clinics.subscriptions.index', $clinic, false),
            'filters' => $filters,
            'terms' => $query->paginate($clinic, $filters, $at),
            'coverage' => $coverage ? $query->row($coverage, $at) : null,
            'plans' => $manage ? SubscriptionPlan::query()->where('status', 'active')->orderBy('code')->get(['id', 'name', 'code']) : [],
            'canManage' => $manage,
            'canViewEvents' => $request->user()->can(Permission::VIEW_SUBSCRIPTION_EVENTS),
            'canViewPayments' => app(\App\Policies\SubscriptionPaymentPolicy::class)->allows($request->user(), 'view'),
        ]);
    }

    public function store(StoreClinicSubscriptionRequest $request, Clinic $clinic, ClinicSubscriptions $subscriptions): RedirectResponse
    {
        $subscriptions->assign($request->user(), $clinic, $request->validated());

        return back();
    }

    public function cancel(Request $request, Clinic $clinic, int $term, ClinicSubscriptions $subscriptions): RedirectResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $subscriptions->cancel($request->user(), $clinic, $term, $input['reason']);

        return back();
    }

    public function renewal(Request $request, Clinic $clinic, int $term, ClinicSubscriptions $subscriptions): RedirectResponse
    {
        $input = $request->validate(['auto_renew' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500']]);
        $subscriptions->setRenewal($request->user(), $clinic, $term, $request->boolean('auto_renew'), $input['reason'] ?? null);

        return back();
    }
}
