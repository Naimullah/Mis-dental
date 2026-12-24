<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Requests\Finance\PaymentAllocationRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Finance\PaymentAllocationService;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class PaymentAllocationController
{
    public function __construct(private PaymentAllocationService $service) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:80', 'currency' => 'nullable|alpha:ascii|size:3',
            'sort' => 'in:applied_at,applied_amount', 'dir' => 'in:asc,desc', 'page' => 'integer|min:1',
            'receipt' => 'nullable|string|max:40', 'payment' => 'nullable|integer|min:1', 'invoice' => 'nullable|string|max:40',
        ]);
        $page = $this->service->listing($request->user(), $branch, $filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page['allocations']);
        }
        $choices = $page['can']['create'] ? $this->service->choices($request->user(), $branch, $filters) : ['payments' => [], 'invoices' => []];

        return Inertia::render('clinic/payment-allocations/index', $page + $choices + [
            'url' => $request->url(), 'branchName' => $branch->name, 'filters' => $filters,
        ]);
    }

    public function store(PaymentAllocationRequest $request, string $clinic, ClinicBranch $branch)
    {
        $this->service->apply($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(PaymentAllocationRequest $request, string $clinic, ClinicBranch $branch, int $allocation)
    {
        $this->service->apply($request->user(), $branch, $request->validated(), $allocation);

        return back(303);
    }
}
