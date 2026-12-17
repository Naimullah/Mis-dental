<?php

namespace App\Http\Controllers\Clinic\AppointmentEvents;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointments\AppointmentEvent;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\AppointmentEvents\AppointmentEventService;
use App\Services\Appointments\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only status history of a branch's appointments. There is no create, update or delete action anywhere. */
final class AppointmentEventController extends Controller
{
    public function __construct(
        private readonly AppointmentEventService $events,
        private readonly AppointmentService $appointments,
    ) {}

    /**
     * JSON for API calls; the Inertia page for the browser. Times are shown in the branch time zone. Search matches the
     * appointment number or the patient's name or number. The note is included only with the reason permission.
     */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => ['nullable', Rule::in(AppointmentStatus::values())],
            'actor_id' => ['nullable', 'integer', 'min:1'],
            'appointment_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => [Rule::in(['occurred_at', 'appointment_no', 'new_status', 'actor'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $user = $request->user();
        $zone = $this->appointments->zone($branch);
        $granted = $this->events->granted($user, $branch);
        $mayNote = in_array(Permission::REASON_APPOINTMENTS, $granted, true);

        $query = $this->events->visible($user, $branch)
            ->join('appointments', fn ($join) => $join->on('appointments.clinic_id', '=', 'appointment_events.clinic_id')->on('appointments.id', '=', 'appointment_events.appointment_id'))
            ->join('patients', fn ($join) => $join->on('patients.clinic_id', '=', 'appointments.clinic_id')->on('patients.id', '=', 'appointments.patient_id'))
            ->join('users', 'users.id', '=', 'appointment_events.actor_user_id');
        if (($filters['status'] ?? null) !== null) {
            $query->where('appointment_events.new_status', $filters['status']);
        }
        foreach (['actor_id' => 'appointment_events.actor_user_id', 'appointment_id' => 'appointment_events.appointment_id'] as $key => $column) {
            if (($filters[$key] ?? null) !== null) {
                $query->where($column, $filters[$key]);
            }
        }
        if (($filters['from'] ?? null) !== null) {
            $query->where('appointment_events.occurred_at', '>=', Carbon::createFromFormat('Y-m-d', $filters['from'], $zone)->startOfDay()->utc()->format('Y-m-d H:i:s'));
        }
        if (($filters['to'] ?? null) !== null) {
            $query->where('appointment_events.occurred_at', '<', Carbon::createFromFormat('Y-m-d', $filters['to'], $zone)->startOfDay()->addDay()->utc()->format('Y-m-d H:i:s'));
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(appointments.appointment_no LIKE ? ESCAPE '!' OR patients.first_name LIKE ? ESCAPE '!' OR patients.last_name LIKE ? ESCAPE '!' OR patients.patient_no LIKE ? ESCAPE '!')", array_fill(0, 4, $like));
        }
        $sort = $filters['sort'] ?? 'occurred_at';
        $column = match ($sort) {
            'appointment_no' => 'appointments.appointment_no',
            'actor' => 'users.name',
            default => 'appointment_events.'.$sort,
        };

        $columns = ['appointment_events.id', 'appointment_events.appointment_id', 'appointment_events.previous_status', 'appointment_events.new_status',
            'appointment_events.occurred_at', 'appointments.appointment_no', 'patients.patient_no', 'patients.first_name as patient_first_name',
            'patients.last_name as patient_last_name', 'users.name as actor_name'];
        if ($mayNote) {
            $columns[] = 'appointment_events.note';
        }
        $direction = $filters['dir'] ?? 'desc';
        $page = $query->orderBy($column, $direction)->orderBy('appointment_events.id', $direction)
            ->paginate($filters['per_page'] ?? 25, $columns)->appends($filters);
        $page->through(function (AppointmentEvent $row) use ($zone, $mayNote): array {
            $item = [
                'id' => $row->id, 'appointment_id' => $row->appointment_id, 'appointment_no' => $row->getAttribute('appointment_no'),
                'patient_no' => $row->getAttribute('patient_no'),
                'patient_name' => trim($row->getAttribute('patient_first_name').' '.$row->getAttribute('patient_last_name')),
                'previous_status' => $row->previous_status?->value, 'new_status' => $row->new_status->value, 'actor_name' => $row->getAttribute('actor_name'),
                'occurred_at' => $row->occurred_at->copy()->utc()->format('Y-m-d H:i:s'),
                'occurred_at_local' => $row->occurred_at->copy()->setTimezone($zone)->format('Y-m-d H:i'),
            ];
            if ($mayNote) {
                $item['note'] = $row->getRawOriginal('note');
            }

            return $item;
        });

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        return Inertia::render('clinic/appointment-events/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name, 'time_zone' => $zone],
            'events' => $page,
            'filters' => $filters,
            'actors' => $this->events->actors($user, $branch),
            'base' => route('clinic.appointment_events.index', [$branch->clinic_id, $branch->getKey()], false),
            'appointmentsUrl' => route('clinic.appointments.index', [$branch->clinic_id, $branch->getKey()], false),
            'abilities' => ['note' => $mayNote],
        ]);
    }
}
