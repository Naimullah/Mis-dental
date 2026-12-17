<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\Weekday;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchWorkingHoursRequest;
use App\Models\Branches\BranchWorkingHour;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\BranchWorkingHoursService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** T02.05 weekly working hours of one branch. The week is replaced as a whole. */
class BranchWorkingHoursController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $open = $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed;

        return Inertia::render('platform/tenants/clinics/branches/working-hours/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'time_zone']),
            'branchWorkingHoursUrl' => route('platform.tenants.clinics.branches.working-hours.index', [$clinic, $branch], false),
            'weekdays' => array_map(fn (Weekday $day): array => ['value' => $day->value, 'label' => $day->label()], Weekday::displayOrder(app()->getLocale())),
            'shifts' => $branch->workingHours()->orderBy('weekday')->orderBy('shift_no')->get()
                ->map(fn (BranchWorkingHour $row): array => $row->only(['weekday', 'shift_no', 'opens_at', 'closes_at']))->all(),
            'maxShifts' => BranchWorkingHoursService::MAX_SHIFTS_PER_DAY,
            'canManage' => $open && $request->user()->can(Permission::MANAGE_BRANCH_WORKING_HOURS),
        ]);
    }

    public function update(SaveBranchWorkingHoursRequest $request, Clinic $clinic, ClinicBranch $branch, BranchWorkingHoursService $service): RedirectResponse
    {
        $service->replace($request->user(), $clinic, $branch, $request->validated('shifts'));

        return back();
    }
}
