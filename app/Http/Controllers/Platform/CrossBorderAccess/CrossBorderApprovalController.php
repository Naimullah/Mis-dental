<?php

namespace App\Http\Controllers\Platform\CrossBorderAccess;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitCrossBorderApprovalRequest;
use App\Models\Clinics\Clinic;
use App\Models\CrossBorderAccess\CrossBorderAccessApproval;
use App\Models\Permissions\Permission;
use App\Services\Clinics\CrossBorderApprovalQuery;
use App\Services\Clinics\CrossBorderApprovals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Cross-border access approvals of one clinic. There is no edit and no delete. */
class CrossBorderApprovalController extends Controller
{
    public function index(Request $request, Clinic $clinic, CrossBorderApprovalQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/tenants/clinics/cross-border-approvals/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'approvalsUrl' => route('platform.tenants.clinics.cross-border-approvals.index', $clinic, false),
            'approvals' => $query->paginate($clinic, $filters, $request->user()->id),
            'filters' => $filters,
            'statuses' => CrossBorderAccessApproval::STATUSES,
            'countries' => DB::table('countries')->orderBy('english_name')->get(['iso2', 'english_name', 'is_active']),
            'canSubmit' => $request->user()->can(Permission::SUBMIT_CROSS_BORDER_APPROVALS),
            'canDecide' => $request->user()->can(Permission::DECIDE_CROSS_BORDER_APPROVALS),
            'isOpen' => $clinic->status !== ClinicStatus::Closed,
        ]);
    }

    public function store(SubmitCrossBorderApprovalRequest $request, Clinic $clinic, CrossBorderApprovals $service): RedirectResponse
    {
        $service->submit($request->user(), $clinic, $request->validated());

        return back();
    }

    public function decide(Request $request, Clinic $clinic, int $approval, CrossBorderApprovals $service): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'denied', 'revoked'])],
            'approved_by' => ['missing'],
        ]);
        $service->decide($request->user(), $clinic, $approval, $input['decision']);

        return back();
    }
}
