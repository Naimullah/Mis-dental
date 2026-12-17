<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Http\Controllers\Controller;
use App\Models\Clinics\Clinic;
use App\Services\SubscriptionEventQuery;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** P04.06 subscription history. Read only: events are written by the subscription service alone. */
class SubscriptionEventController extends Controller
{
    public function index(Request $request, Clinic $clinic, int $term, SubscriptionEventQuery $query): Response
    {
        $subscription = $clinic->subscriptions()->with('plan:id,name,code')->findOrFail($term);
        $filters = $query->filters($request);
        $subscriptionsUrl = route('platform.tenants.clinics.subscriptions.index', $clinic, false);

        return Inertia::render('platform/tenants/clinics/subscriptions/events', [
            'clinic' => $clinic->only(['id', 'name']),
            'plan' => $subscription->plan->only(['code', 'name']),
            'subscriptionsUrl' => $subscriptionsUrl,
            'eventsUrl' => "{$subscriptionsUrl}/{$subscription->id}/events",
            'filters' => $filters,
            'events' => $query->paginate($subscription, $filters),
        ]);
    }
}
