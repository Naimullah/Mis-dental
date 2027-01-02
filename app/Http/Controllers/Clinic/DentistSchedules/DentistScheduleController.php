<?php

namespace App\Http\Controllers\Clinic\DentistSchedules;

use App\Http\Controllers\Controller;
use App\Http\Requests\DentistSchedules\DentistScheduleRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\DentistSchedules\DentistScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DentistScheduleController extends Controller
{
    public function __construct(
        private readonly DentistScheduleService $schedules,
        private readonly BranchMembershipAccess $access,
    ) {}

    /** JSON for API calls; the Inertia page for the browser. Search matches the dentist's name or registration number. */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => [Rule::in(['all', 'active', 'inactive', 'archived'])],
            'weekday' => ['nullable', 'integer', 'between:1,7'],
            'dentist_id' => ['nullable', 'integer', 'min:1'],
            'sort' => [Rule::in(['weekday', 'starts_at_local', 'effective_from', 'status', 'dentist'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->schedules->visible($request->user(), $branch)
            ->join('dentists', fn ($join) => $join->on('dentists.clinic_id', '=', 'dentist_schedules.clinic_id')->on('dentists.id', '=', 'dentist_schedules.dentist_id'))
            ->join('employees', 'employees.id', '=', 'dentists.employee_id')
            ->leftJoin('clinic_rooms', fn ($join) => $join->on('clinic_rooms.clinic_id', '=', 'dentist_schedules.clinic_id')
                ->on('clinic_rooms.branch_id', '=', 'dentist_schedules.branch_id')->on('clinic_rooms.id', '=', 'dentist_schedules.room_id'));
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('dentist_schedules.status', $status);
        }
        if (($filters['weekday'] ?? null) !== null) {
            $query->where('dentist_schedules.weekday', $filters['weekday']);
        }
        if (($filters['dentist_id'] ?? null) !== null) {
            $query->where('dentist_schedules.dentist_id', $filters['dentist_id']);
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(employees.first_name LIKE ? ESCAPE '!' OR employees.last_name LIKE ? ESCAPE '!' OR dentists.professional_registration_no LIKE ? ESCAPE '!')", [$like, $like, $like]);
        }
        $sort = $filters['sort'] ?? 'weekday';
        $column = $sort === 'dentist' ? 'employees.last_name' : 'dentist_schedules.'.$sort;
        $direction = $filters['dir'] ?? 'asc';
        if ($sort === 'weekday') {
            $query->orderBy($column, $direction)->orderBy('dentist_schedules.starts_at_local', $direction);
        } else {
            $query->orderBy($column, $direction);
        }

        $page = $query->orderBy('dentist_schedules.id')
            ->paginate($filters['per_page'] ?? 25, [
                'dentist_schedules.id', 'dentist_schedules.dentist_id', 'dentist_schedules.weekday', 'dentist_schedules.starts_at_local',
                'dentist_schedules.ends_at_local', 'dentist_schedules.slot_minutes', 'dentist_schedules.effective_from',
                'dentist_schedules.effective_to', 'dentist_schedules.status', 'dentist_schedules.room_id', 'dentist_schedules.deleted_at',
                'employees.first_name as dentist_first_name', 'employees.last_name as dentist_last_name', 'clinic_rooms.code as room_code',
            ])->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $granted = $this->access->permissions($request->user(), $branch);
        $can = fn (string $code): bool => in_array($code, $granted, true);
        $writes = $can(Permission::CREATE_DENTIST_SCHEDULES) || $can(Permission::UPDATE_DENTIST_SCHEDULES);

        return Inertia::render('clinic/dentist-schedules/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name],
            'schedules' => $page,
            'timeOff' => $this->schedules->timeOff($request->user(), $branch),
            'filters' => $filters,
            'options' => $writes ? $this->schedules->options($request->user(), $branch) : ['dentists' => [], 'rooms' => []],
            'base' => route('clinic.dentist_schedules.index', [$branch->clinic_id, $branch->getKey()], false),
            'abilities' => [
                'create' => $can(Permission::CREATE_DENTIST_SCHEDULES),
                'update' => $can(Permission::UPDATE_DENTIST_SCHEDULES),
                'archive' => $can(Permission::ARCHIVE_DENTIST_SCHEDULES),
                'restore' => $can(Permission::RESTORE_DENTIST_SCHEDULES),
            ],
        ]);
    }

    public function requestTimeOff(Request $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $data = $request->validate([
            'dentist_id' => ['required', 'integer', 'min:1'],
            'starts_at_local' => ['required', 'string', 'max:16'],
            'ends_at_local' => ['required', 'string', 'max:16'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $this->schedules->changeTimeOff($request->user(), $branch, null, 'pending', $data);

        return back(303);
    }

    public function changeTimeOff(Request $request, string $clinic, ClinicBranch $branch, int $leave, string $action): RedirectResponse
    {
        $this->schedules->changeTimeOff($request->user(), $branch, $leave, $action);

        return back(303);
    }

    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        return response()->json($this->schedules->options($request->user(), $branch))->header('Cache-Control', 'private, no-store');
    }

    public function store(DentistScheduleRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->schedules->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(DentistScheduleRequest $request, string $clinic, ClinicBranch $branch, int $schedule): RedirectResponse
    {
        $this->schedules->update($request->user(), $branch, $schedule, $request->validated());

        return back(303);
    }

    public function activate(Request $request, string $clinic, ClinicBranch $branch, int $schedule): RedirectResponse
    {
        $this->schedules->activate($request->user(), $branch, $schedule);

        return back(303);
    }

    public function deactivate(Request $request, string $clinic, ClinicBranch $branch, int $schedule): RedirectResponse
    {
        $this->schedules->deactivate($request->user(), $branch, $schedule);

        return back(303);
    }

    public function archive(Request $request, string $clinic, ClinicBranch $branch, int $schedule): RedirectResponse
    {
        $this->schedules->archive($request->user(), $branch, $schedule);

        return back(303);
    }

    public function restore(Request $request, string $clinic, ClinicBranch $branch, int $schedule): RedirectResponse
    {
        $this->schedules->restore($request->user(), $branch, $schedule);

        return back(303);
    }
}
