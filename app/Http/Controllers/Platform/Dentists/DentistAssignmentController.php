<?php

namespace App\Http\Controllers\Platform\Dentists;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\DentistAssignments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** T05.08 dentist branch assignments. There is no delete: an assignment is ended or cancelled. */
class DentistAssignmentController extends Controller
{
    public function all(Request $request, DentistAssignments $assignments): Response
    {
        $filters = $assignments->filters($request);

        return Inertia::render('platform/tenants/clinics/dentists/assignments', [
            'clinic' => null,
            'dentist' => null,
            'assignmentsUrl' => route('platform.tenants.dentist-assignments.index', [], false),
            'filters' => $filters,
            'assignments' => $assignments->paginate(null, $filters),
            'branches' => [],
            'canManage' => false,
        ]);
    }

    public function index(Request $request, Clinic $clinic, int $dentist, DentistAssignments $assignments): Response
    {
        $record = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.clinic_id', $clinic->id)->where('d.id', $dentist)
            ->first(['d.id', 'd.professional_registration_no', 'e.first_name', 'e.last_name']);
        abort_if($record === null, 404);
        $filters = $assignments->filters($request);
        $dentistsUrl = route('platform.tenants.clinics.dentists.index', $clinic, false);

        return Inertia::render('platform/tenants/clinics/dentists/assignments', [
            'clinic' => $clinic->only(['id', 'name']),
            'dentist' => (array) $record,
            'dentistsUrl' => $dentistsUrl,
            'assignmentsUrl' => "{$dentistsUrl}/{$record->id}/assignments",
            'filters' => $filters,
            'assignments' => $assignments->paginate($record->id, $filters),
            'branches' => $clinic->branches()->orderBy('name')->get(['id', 'name', 'status'])
                ->map(fn ($branch): array => ['id' => $branch->id, 'name' => $branch->name, 'closed' => $branch->status === BranchStatus::Closed]),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_DENTIST_ASSIGNMENTS),
        ]);
    }

    public function store(Request $request, Clinic $clinic, int $dentist, DentistAssignments $assignments): RedirectResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['missing'],
            'clinic_id' => ['missing'],
            'dentist_id' => ['missing'],
        ], [], $this->labels());
        $assignments->create($request->user(), $clinic, $dentist, $input);

        return back();
    }

    public function update(Request $request, Clinic $clinic, int $dentist, int $assignment, DentistAssignments $assignments): RedirectResponse
    {
        $input = $request->validate([
            'ends_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'branch_id' => ['missing'],
            'starts_on' => ['missing'],
            'status' => ['missing'],
        ], [], $this->labels());
        $assignments->update($request->user(), $clinic, $dentist, $assignment, $input['ends_on']);

        return back();
    }

    public function end(Request $request, Clinic $clinic, int $dentist, int $assignment, DentistAssignments $assignments): RedirectResponse
    {
        $input = $request->validate(['ends_on' => ['required', 'date_format:Y-m-d']], [], $this->labels());
        $assignments->end($request->user(), $clinic, $dentist, $assignment, $input['ends_on']);

        return back();
    }

    public function cancel(Request $request, Clinic $clinic, int $dentist, int $assignment, DentistAssignments $assignments): RedirectResponse
    {
        $assignments->cancel($request->user(), $clinic, $dentist, $assignment);

        return back();
    }

    /** Field names as the forms label them, for validation messages. */
    private function labels(): array
    {
        return ['branch_id' => mb_strtolower(__('Branch')), 'starts_on' => mb_strtolower(__('Starts on')), 'ends_on' => mb_strtolower(__('Ends on'))];
    }
}
