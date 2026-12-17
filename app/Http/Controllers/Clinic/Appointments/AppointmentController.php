<?php

namespace App\Http\Controllers\Clinic\Appointments;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Appointments\AppointmentRequest;
use App\Models\Appointments\Appointment;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Appointments\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class AppointmentController extends Controller
{
    public function __construct(private readonly AppointmentService $appointments) {}

    /**
     * JSON for API calls; the Inertia page for the browser. Times are shown in the branch time zone; the reason is
     * included only for actors holding the reason permission. Search matches the patient name or number, the
     * dentist name or the appointment number.
     */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => [Rule::in(['all', ...AppointmentStatus::values(), 'archived'])],
            'dentist_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'sort' => [Rule::in(['starts_at', 'appointment_no', 'status', 'patient', 'dentist'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $user = $request->user();
        $this->appointments->sweep($user, $branch);
        $zone = $this->appointments->zone($branch);
        $granted = $this->appointments->granted($user, $branch);
        $can = fn (string $code): bool => in_array($code, $granted, true);

        $query = $this->appointments->visible($user, $branch)
            ->join('patients', fn ($join) => $join->on('patients.clinic_id', '=', 'appointments.clinic_id')->on('patients.id', '=', 'appointments.patient_id'))
            ->join('dentists', fn ($join) => $join->on('dentists.clinic_id', '=', 'appointments.clinic_id')->on('dentists.id', '=', 'appointments.dentist_id'))
            ->join('employees', 'employees.id', '=', 'dentists.employee_id')
            ->join('clinic_services', fn ($join) => $join->on('clinic_services.clinic_id', '=', 'appointments.clinic_id')->on('clinic_services.id', '=', 'appointments.clinic_service_id'))
            ->leftJoin('clinic_rooms', fn ($join) => $join->on('clinic_rooms.clinic_id', '=', 'appointments.clinic_id')
                ->on('clinic_rooms.branch_id', '=', 'appointments.branch_id')->on('clinic_rooms.id', '=', 'appointments.room_id'));
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('appointments.status', $status);
        }
        if (($filters['dentist_id'] ?? null) !== null) {
            $query->where('appointments.dentist_id', $filters['dentist_id']);
        }
        if (($filters['date'] ?? null) !== null) {
            $from = Carbon::createFromFormat('Y-m-d', $filters['date'], $zone)->startOfDay()->utc();
            $query->where('appointments.starts_at', '>=', $from->format('Y-m-d H:i:s'))
                ->where('appointments.starts_at', '<', $from->copy()->addDay()->format('Y-m-d H:i:s'));
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(patients.first_name LIKE ? ESCAPE '!' OR patients.last_name LIKE ? ESCAPE '!' OR patients.patient_no LIKE ? ESCAPE '!' OR employees.first_name LIKE ? ESCAPE '!' OR employees.last_name LIKE ? ESCAPE '!' OR appointments.appointment_no LIKE ? ESCAPE '!')", array_fill(0, 6, $like));
        }
        $sort = $filters['sort'] ?? 'starts_at';
        $column = match ($sort) {
            'patient' => 'patients.last_name',
            'dentist' => 'employees.last_name',
            default => 'appointments.'.$sort,
        };

        $columns = ['appointments.id', 'appointments.appointment_no', 'appointments.patient_id', 'appointments.dentist_id', 'appointments.room_id',
            'appointments.clinic_service_id', 'appointments.starts_at', 'appointments.ends_at', 'appointments.status', 'appointments.source',
            'appointments.pending_expires_at', 'appointments.deleted_at', 'patients.patient_no', 'patients.first_name as patient_first_name',
            'patients.last_name as patient_last_name', 'employees.first_name as dentist_first_name', 'employees.last_name as dentist_last_name',
            'clinic_services.display_name as service_name', 'clinic_rooms.code as room_code'];
        $mayReason = $can(Permission::REASON_APPOINTMENTS);
        if ($mayReason) {
            $columns[] = 'appointments.reason';
        }
        $now = Carbon::now('UTC');
        $page = $query->orderBy($column, $filters['dir'] ?? 'asc')->orderBy('appointments.id')->paginate($filters['per_page'] ?? 25, $columns)->appends($filters);
        $page->through(function (Appointment $row) use ($zone, $now, $mayReason): array {
            $item = [
                'id' => $row->id, 'appointment_no' => $row->appointment_no, 'patient_id' => $row->patient_id, 'dentist_id' => $row->dentist_id,
                'room_id' => $row->room_id, 'clinic_service_id' => $row->clinic_service_id, 'status' => $row->status->value, 'source' => $row->source->value,
                'starts_at' => $row->starts_at->copy()->utc()->format('Y-m-d H:i:s'), 'ends_at' => $row->ends_at->copy()->utc()->format('Y-m-d H:i:s'),
                'starts_at_local' => $row->starts_at->copy()->setTimezone($zone)->format('Y-m-d H:i'), 'ends_at_local' => $row->ends_at->copy()->setTimezone($zone)->format('H:i'),
                'pending_expires_at' => $row->pending_expires_at?->copy()->utc()->format('Y-m-d H:i:s'),
                'lapsed' => $row->pending_expires_at !== null && $row->pending_expires_at->lessThanOrEqualTo($now),
                'deleted_at' => $row->getRawOriginal('deleted_at'),
                'patient_no' => $row->getAttribute('patient_no'), 'patient_name' => trim($row->getAttribute('patient_first_name').' '.$row->getAttribute('patient_last_name')),
                'dentist_name' => trim($row->getAttribute('dentist_first_name').' '.$row->getAttribute('dentist_last_name')),
                'service_name' => $row->getAttribute('service_name'), 'room_code' => $row->getAttribute('room_code'),
            ];
            if ($mayReason) {
                $item['reason'] = $row->getRawOriginal('reason');
            }

            return $item;
        });

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $writes = $can(Permission::CREATE_APPOINTMENTS) || $can(Permission::UPDATE_APPOINTMENTS);

        return Inertia::render('clinic/appointments/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name, 'time_zone' => $zone],
            'appointments' => $page,
            'filters' => $filters,
            'options' => $writes ? $this->appointments->options($user, $branch) : ['patients' => [], 'dentists' => [], 'services' => [], 'rooms' => []],
            'base' => route('clinic.appointments.index', [$branch->clinic_id, $branch->getKey()], false),
            'eventsUrl' => $can(Permission::VIEW_APPOINTMENT_EVENTS) ? route('clinic.appointment_events.index', [$branch->clinic_id, $branch->getKey()], false) : null,
            'abilities' => [
                'create' => $can(Permission::CREATE_APPOINTMENTS), 'update' => $can(Permission::UPDATE_APPOINTMENTS), 'cancel' => $can(Permission::CANCEL_APPOINTMENTS),
                'archive' => $can(Permission::ARCHIVE_APPOINTMENTS), 'restore' => $can(Permission::RESTORE_APPOINTMENTS), 'reason' => $mayReason,
            ],
        ]);
    }

    public function options(Request $request, string $clinic, ClinicBranch $branch): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:80']]);

        return response()->json($this->appointments->options($request->user(), $branch, $request->query('q') === null ? null : (string) $request->query('q')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(AppointmentRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->appointments->book($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(AppointmentRequest $request, string $clinic, ClinicBranch $branch, int $appointment): RedirectResponse
    {
        $this->appointments->reschedule($request->user(), $branch, $appointment, $request->validated());

        return back(303);
    }

    public function act(Request $request, string $clinic, ClinicBranch $branch, int $appointment): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500', 'regex:/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*\z/u']]);
        $this->appointments->act($request->user(), $branch, $appointment, (string) $request->route('action'), $data['note'] ?? null);

        return back(303);
    }

    public function archive(Request $request, string $clinic, ClinicBranch $branch, int $appointment): RedirectResponse
    {
        $this->appointments->archive($request->user(), $branch, $appointment);

        return back(303);
    }

    public function restore(Request $request, string $clinic, ClinicBranch $branch, int $appointment): RedirectResponse
    {
        $this->appointments->restore($request->user(), $branch, $appointment);

        return back(303);
    }
}
