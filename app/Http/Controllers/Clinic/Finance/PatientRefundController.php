<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\PatientRefundStatus;
use App\Http\Requests\Finance\PatientRefundRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Finance\PatientRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class PatientRefundController
{
    public function __construct(private readonly PatientRefundService $service) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:80', 'status' => ['nullable', Rule::in(PatientRefundStatus::values())],
            'currency' => 'nullable|alpha:ascii|size:3', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'sort' => 'in:created_at,refund_no,amount,status', 'dir' => 'in:asc,desc', 'page' => 'integer|min:1',
            'receipt' => 'nullable|string|max:40',
        ]);
        $page = $this->service->listing($request->user(), $branch, $filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page['refunds']);
        }
        $payment = $page['can']['create'] && ($filters['receipt'] ?? '') !== ''
            ? $this->service->refundable($request->user(), $branch, $filters['receipt']) : null;

        return Inertia::render('clinic/patient-refunds/index', $page + [
            'payment' => $payment, 'url' => $request->url(), 'branchName' => $branch->name, 'filters' => $filters,
        ]);
    }

    public function store(PatientRefundRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->service->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(PatientRefundRequest $request, string $clinic, ClinicBranch $branch, int $refund): RedirectResponse
    {
        $this->service->update($request->user(), $branch, $refund, $request->validated());

        return back(303);
    }

    public function approve(PatientRefundRequest $request, string $clinic, ClinicBranch $branch, int $refund): RedirectResponse
    {
        $this->service->approve($request->user(), $branch, $refund);

        return back(303);
    }

    public function reject(PatientRefundRequest $request, string $clinic, ClinicBranch $branch, int $refund): RedirectResponse
    {
        $this->service->reject($request->user(), $branch, $refund);

        return back(303);
    }

    public function pay(PatientRefundRequest $request, string $clinic, ClinicBranch $branch, int $refund): RedirectResponse
    {
        $this->service->pay($request->user(), $branch, $refund);

        return back(303);
    }
}
