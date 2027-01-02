<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\SubscriptionPaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SubscriptionPaymentRequest;
use App\Models\Clinics\Clinic;
use App\Policies\SubscriptionPaymentPolicy;
use App\Services\SubscriptionPayments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class SubscriptionPaymentController extends Controller
{
    public function __construct(private SubscriptionPayments $payments) {}

    public function index(Request $request, Clinic $clinic, int $term, SubscriptionPaymentPolicy $policy): Response
    {
        $actor = $request->user();
        $query = $this->payments->listing($actor, $clinic, $term);
        $filters = $request->validate([
            'q' => 'nullable|string|max:40', 'status' => ['nullable', Rule::enum(SubscriptionPaymentStatus::class)],
            'sort' => 'sometimes|in:newest,oldest,reference', 'page' => 'sometimes|integer|min:1|max:100000',
        ]);
        if (filled($filters['q'] ?? null)) {
            $termText = strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("payment_reference LIKE ? ESCAPE '!'", ['%'.$termText.'%']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }
        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('id'),
            'reference' => $query->orderBy('payment_reference'),
            default => $query->orderByDesc('id'),
        };

        return Inertia::render('platform/tenants/clinics/subscriptions/payments', [
            'clinic' => $clinic->only(['name', 'id']), 'term' => $term, 'filters' => $filters,
            'url' => route('platform.tenants.clinics.subscriptions.payments.index', [$clinic, $term], false),
            'payments' => $query->paginate(15)->appends($filters),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->get(['code', 'minor_units']),
            'canCreate' => $policy->allows($actor, 'create'), 'canUpdate' => $policy->allows($actor, 'update'),
            'verificationAvailable' => $this->payments->verificationAvailable(),
        ]);
    }

    public function store(SubscriptionPaymentRequest $request, Clinic $clinic, int $term): RedirectResponse
    {
        $this->payments->register($request->user(), $clinic, $term, $request->validated());

        return to_route('platform.tenants.clinics.subscriptions.payments.index', [$clinic, $term]);
    }

    public function confirm(SubscriptionPaymentRequest $request, Clinic $clinic, int $term, int $payment): RedirectResponse
    {
        $this->payments->confirm($request->user(), $clinic, $term, $payment);

        return back();
    }

    public function fail(SubscriptionPaymentRequest $request, Clinic $clinic, int $term, int $payment): RedirectResponse
    {
        $this->payments->fail($request->user(), $clinic, $term, $payment);

        return back();
    }

    public function reverse(SubscriptionPaymentRequest $request, Clinic $clinic, int $term, int $payment): RedirectResponse
    {
        $this->payments->reverse($request->user(), $clinic, $term, $payment);

        return back();
    }
}
