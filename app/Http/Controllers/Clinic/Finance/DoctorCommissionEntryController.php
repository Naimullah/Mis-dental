<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\DoctorCommissionStatus;
use App\Http\Requests\Finance\DoctorCommissionRequest;
use App\Models\Branches\ClinicBranch;
use App\Services\Finance\DoctorCommissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DoctorCommissionEntryController
{
    public function __construct(private DoctorCommissionService $service) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch): Response
    {
        $filters = $request->validate(['q' => 'nullable|string|max:80', 'source' => 'nullable|string|max:80',
            'status' => ['nullable', Rule::enum(DoctorCommissionStatus::class)], 'sort' => 'in:accrued_on,earned_amount',
            'dir' => 'in:asc,desc', 'page' => 'integer|min:1']);

        return Inertia::render('clinic/doctor-commission-entries/index', $this->service->listing($request->user(), $branch, $filters) + [
            'url' => $request->url(), 'branchName' => $branch->name, 'filters' => $filters,
        ]);
    }

    public function accrue(DoctorCommissionRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->service->accrue($request->user(), $branch, $request->integer('payment_allocation_id'), $request->integer('contract_id'),
            $request->integer('replaces_id') ?: null);

        return back(303);
    }

    public function transition(DoctorCommissionRequest $request, string $clinic, ClinicBranch $branch, int $entry): RedirectResponse
    {
        $this->service->transition($request->user(), $branch, $entry, $request->action(), $request->validated('reason'), $request->validated('evidence'));

        return back(303);
    }
}
