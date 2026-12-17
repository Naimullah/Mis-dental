<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentEvent;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use App\Services\ClinicRooms\ClinicRoomService;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Appointments of one branch. Every operation needs an active membership of that branch granting the view permission and
 * the matching action permission; every query is limited to that clinic and branch (only the overlap check looks at the
 * dentist's other branches, and it never reveals them). The reason needs its own permission and is never audited.
 * A booking starts pending (a hold) or confirmed, or arrived for a walk-in; afterwards the status moves only through the
 * named actions (confirm, arrive, start, complete, no-show, expire, cancel). Rules checked on every booking or
 * reschedule: branch open, patient active and visible at the branch, dentist active, assigned and (except for walk-ins)
 * covered by an active schedule on the slot grid, service active, room usable, and no overlap for the dentist (with the
 * branch buffer) or the room. Lapsed holds are expired before a booking is checked. The `appointment_events` row waits
 * for table 066; every change writes the signed audit event.
 */
final class AppointmentService
{
    /**
     * Later tables that reference an appointment, and the column that does. Unknown shapes fail closed. The appointment's
     * own event history is not listed: events stay and stay readable when an appointment is archived.
     */
    private const DEPENDENTS = [
        'examinations' => 'appointment_id',
        'treatment_sessions' => 'appointment_id',
        'online_booking_public_tokens' => 'appointment_id',
    ];

    /** Action name => [target status, audit event]. */
    private const ACTIONS = [
        'confirm' => [AppointmentStatus::Confirmed, 'confirmed'],
        'arrive' => [AppointmentStatus::Arrived, 'arrived'],
        'start' => [AppointmentStatus::InTreatment, 'started'],
        'complete' => [AppointmentStatus::Completed, 'completed'],
        'no-show' => [AppointmentStatus::NoShow, 'no_show'],
        'expire' => [AppointmentStatus::Expired, 'expired'],
        'cancel' => [AppointmentStatus::Cancelled, 'cancelled'],
    ];

    private const DEFAULT_HOLD_MINUTES = 30;

    private const DEFAULT_LENGTH_MINUTES = 30;

    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly AuditTrail $audit,
        private readonly ClinicRoomService $rooms,
        private readonly AppointmentNumberAllocator $numbers,
    ) {}

    /** @return Builder<Appointment> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $branch = $this->authorize($actor, $branch);

        return Appointment::forBranch((int) $branch->clinic_id, (int) $branch->getKey());
    }

    /** Expires lapsed pending holds of the branch (lazy expiry for list views) when the actor may change appointments. */
    public function sweep(User $actor, ClinicBranch $branch): void
    {
        DB::transaction(function () use ($actor, $branch): void {
            $branch = $this->authorize($actor, $branch);
            if (in_array(Permission::UPDATE_APPOINTMENTS, $this->access->permissions($actor, $branch), true)) {
                $this->expireLapsed($actor, $branch);
            }
        }, 3);
    }

    /** @return list<string> The permissions the actor holds at this exact branch. */
    public function granted(User $actor, ClinicBranch $branch): array
    {
        return $this->access->permissions($actor, $branch);
    }

    /** The branch time zone, UTC when none is set or it is unknown. */
    public function zone(ClinicBranch $branch): string
    {
        $zone = (string) $branch->time_zone;
        try {
            return $zone !== '' ? (new DateTimeZone($zone))->getName() : 'UTC';
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /**
     * Pickers for the booking form: patients visible at the branch (searched, at most 20), dentists assigned to it,
     * active services of the clinic and usable rooms of the branch.
     *
     * @return array{patients: list<array{id: int, patient_no: string, name: string}>, dentists: list<array{id: int, name: string}>, services: list<array{id: int, name: string, minutes: int|null}>, rooms: list<array{id: int, code: string, name: string}>}
     */
    public function options(User $actor, ClinicBranch $branch, ?string $term = null): array
    {
        $branch = $this->authorize($actor, $branch);
        abort_unless(array_intersect([Permission::CREATE_APPOINTMENTS, Permission::UPDATE_APPOINTMENTS], $this->access->permissions($actor, $branch)) !== [], 403);
        $clinicId = (int) $branch->clinic_id;

        $patients = [];
        $query = $this->visiblePatients($clinicId, (int) $branch->getKey())->orderBy('patients.last_name')->orderBy('patients.first_name')->orderBy('patients.id')->limit(20);
        if ($term !== null && trim($term) !== '') {
            $like = '%'.strtr(trim($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(patients.first_name LIKE ? ESCAPE '!' OR patients.last_name LIKE ? ESCAPE '!' OR patients.patient_no LIKE ? ESCAPE '!')", [$like, $like, $like]);
        }
        foreach ($query->get(['patients.id', 'patients.patient_no', 'patients.first_name', 'patients.last_name']) as $row) {
            $patients[] = ['id' => (int) $row->id, 'patient_no' => (string) $row->patient_no, 'name' => trim($row->first_name.' '.$row->last_name)];
        }

        $dentists = [];
        $rows = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.clinic_id', $clinicId)->where('d.professional_status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('dentist_branch_assignments as a')->whereColumn('a.dentist_id', 'd.id')
                ->where('a.branch_id', $branch->getKey())->where('a.status', 'active'))
            ->orderBy('e.last_name')->orderBy('e.first_name')->orderBy('d.id')->get(['d.id', 'e.first_name', 'e.last_name']);
        foreach ($rows as $row) {
            $dentists[] = ['id' => (int) $row->id, 'name' => trim($row->first_name.' '.$row->last_name)];
        }

        $services = [];
        foreach (DB::table('clinic_services')->where('clinic_id', $clinicId)->where('is_active', 1)->orderBy('display_name')->get(['id', 'display_name', 'default_duration_minutes']) as $row) {
            $services[] = ['id' => (int) $row->id, 'name' => (string) $row->display_name, 'minutes' => $row->default_duration_minutes === null ? null : (int) $row->default_duration_minutes];
        }

        $rooms = [];
        foreach (DB::table('clinic_rooms')->where('clinic_id', $clinicId)->where('branch_id', $branch->getKey())->where('is_active', 1)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']) as $row) {
            $rooms[] = ['id' => (int) $row->id, 'code' => (string) $row->code, 'name' => (string) $row->name];
        }

        return ['patients' => $patients, 'dentists' => $dentists, 'services' => $services, 'rooms' => $rooms];
    }

    /** @param array<string, mixed> $validated Input validated by AppointmentRequest. */
    public function book(User $actor, ClinicBranch $branch, array $validated): Appointment
    {
        return DB::transaction(function () use ($actor, $branch, $validated): Appointment {
            $branch = $this->authorize($actor, $branch, Permission::CREATE_APPOINTMENTS);
            $reason = $this->reason($actor, $branch, $validated);
            $this->expireLapsed($actor, $branch);

            $walkIn = ($validated['source'] ?? null) === AppointmentSource::WalkIn->value;
            $zone = $this->zone($branch);
            $now = Carbon::now('UTC')->startOfMinute();
            $start = $walkIn ? $now->copy() : $this->localStart($validated['starts_at_local'] ?? null, $zone);
            if (! $walkIn && $start->lessThanOrEqualTo(Carbon::now('UTC'))) {
                throw ValidationException::withMessages(['starts_at_local' => __('Book a time in the future.')]);
            }

            $patientId = (int) ($validated['patient_id'] ?? 0);
            $this->assertPatient($branch, $patientId);
            $end = $this->assertBookable($branch, (int) ($validated['dentist_id'] ?? 0), (int) ($validated['clinic_service_id'] ?? 0),
                isset($validated['room_id']) ? (int) $validated['room_id'] : null, $start, isset($validated['duration_minutes']) ? (int) $validated['duration_minutes'] : null, $walkIn, null, $zone);

            $status = $walkIn ? AppointmentStatus::Arrived : AppointmentStatus::from((string) ($validated['status'] ?? ''));
            $appointment = new Appointment;
            $appointment->forceFill([
                'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->getKey(), 'patient_id' => $patientId,
                'appointment_no' => $this->numbers->allocate((int) $branch->clinic_id), 'status' => $status,
                'source' => $walkIn ? AppointmentSource::WalkIn : AppointmentSource::Staff, 'created_by' => $actor->getKey(),
                'pending_expires_at' => $status === AppointmentStatus::Pending
                    ? $this->earlier($now->copy()->addMinutes((int) ($validated['hold_minutes'] ?? self::DEFAULT_HOLD_MINUTES)), $start) : null,
            ]);
            $appointment->fill([
                'dentist_id' => (int) $validated['dentist_id'], 'room_id' => $validated['room_id'] ?? null,
                'clinic_service_id' => (int) $validated['clinic_service_id'], 'starts_at' => $start, 'ends_at' => $end, 'reason' => $reason,
            ]);
            $this->persist($appointment);
            $this->record($actor, $appointment, 'created', [
                'patient_id' => [null, (string) $appointment->patient_id], 'dentist_id' => [null, (string) $appointment->dentist_id],
                'clinic_service_id' => [null, (string) $appointment->clinic_service_id], 'room_id' => [null, $appointment->room_id === null ? null : (string) $appointment->room_id],
                'starts_at' => [null, $this->stamp($appointment->starts_at)], 'ends_at' => [null, $this->stamp($appointment->ends_at)],
                'status' => [null, $status->value], 'source' => [null, $appointment->source->value],
                'reason' => [null, $reason === null ? null : 'changed'],
            ]);
            $this->recordEvent($actor, $appointment, null, $status, null);

            return $appointment;
        }, 3);
    }

    /** @param array<string, mixed> $validated Input validated by AppointmentRequest. */
    public function reschedule(User $actor, ClinicBranch $branch, int $id, array $validated): Appointment
    {
        return DB::transaction(function () use ($actor, $branch, $id, $validated): Appointment {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_APPOINTMENTS);
            $mayReason = $this->mayUseReason($actor, $branch);
            $reason = $this->reason($actor, $branch, $validated);
            $this->expireLapsed($actor, $branch);
            $appointment = $this->find($branch, $id);
            $zone = $this->zone($branch);
            $status = $appointment->status;

            if ($status->isFinal()) {
                throw ValidationException::withMessages(['status' => __('This appointment can no longer be changed.')]);
            }
            $room = isset($validated['room_id']) ? (int) $validated['room_id'] : null;
            $start = $this->localStart($validated['starts_at_local'] ?? null, $zone);
            $minutes = isset($validated['duration_minutes']) ? (int) $validated['duration_minutes'] : null;

            if (in_array($status, [AppointmentStatus::Arrived, AppointmentStatus::InTreatment], true)) {
                $same = (int) $validated['dentist_id'] === (int) $appointment->dentist_id
                    && (int) $validated['clinic_service_id'] === (int) $appointment->clinic_service_id
                    && $start->equalTo($appointment->starts_at->copy()->utc())
                    && ($minutes === null || $minutes === (int) $appointment->starts_at->diffInMinutes($appointment->ends_at, true));
                if (! $same) {
                    throw ValidationException::withMessages(['status' => __('Only the room and the reason can change after arrival.')]);
                }
                $this->assertRoom($branch, $room);
                if ($room !== null && $this->taken('room_id', $room, (int) $appointment->clinic_id, $appointment->starts_at, $appointment->ends_at, 0, (int) $appointment->getKey())) {
                    throw ValidationException::withMessages(['room_id' => __('This room is already booked at that time.')]);
                }
            } else {
                if ($start->lessThanOrEqualTo(Carbon::now('UTC'))) {
                    throw ValidationException::withMessages(['starts_at_local' => __('Book a time in the future.')]);
                }
                $end = $this->assertBookable($branch, (int) $validated['dentist_id'], (int) $validated['clinic_service_id'], $room, $start, $minutes, false, (int) $appointment->getKey(), $zone);
                $appointment->fill(['dentist_id' => (int) $validated['dentist_id'], 'clinic_service_id' => (int) $validated['clinic_service_id'], 'starts_at' => $start, 'ends_at' => $end]);
                if ($status === AppointmentStatus::Pending && $appointment->pending_expires_at !== null) {
                    $appointment->pending_expires_at = Carbon::instance($this->earlier($appointment->pending_expires_at->copy()->utc(), $start));
                }
            }
            $appointment->room_id = $room;
            if ($mayReason && array_key_exists('reason', $validated)) {
                $appointment->reason = $reason;
            }

            $changes = [];
            foreach (array_keys($appointment->getDirty()) as $field) {
                $changes[$field] = $field === 'reason'
                    ? [null, 'changed']
                    : [$this->text($appointment->getRawOriginal($field)), $this->text($appointment->getAttributes()[$field] ?? null)];
            }
            if ($changes === []) {
                return $appointment;
            }
            $this->persist($appointment);
            $this->record($actor, $appointment, 'updated', $changes);

            return $appointment;
        }, 3);
    }

    /**
     * Runs a named action: confirm, arrive, start, complete, no-show, expire or cancel. Cancel and no-show may carry a
     * private note for the status history; it needs the reason permission and is never audited.
     */
    public function act(User $actor, ClinicBranch $branch, int $id, string $action, ?string $note = null): void
    {
        [$target, $event] = self::ACTIONS[$action] ?? throw new RuntimeException('Unknown appointment action.');
        $note = ($note === null || trim($note) === '') ? null : trim($note);
        if ($note !== null && ! in_array($action, ['cancel', 'no-show'], true)) {
            throw ValidationException::withMessages(['note' => __('A note can be added only when cancelling or recording a no-show.')]);
        }
        $lapsed = DB::transaction(function () use ($actor, $branch, $id, $action, $target, $event, $note): bool {
            $branch = $this->authorize($actor, $branch, $action === 'cancel' ? Permission::CANCEL_APPOINTMENTS : Permission::UPDATE_APPOINTMENTS);
            if ($note !== null) {
                abort_unless($this->mayUseReason($actor, $branch), 403);
            }
            $appointment = $this->find($branch, $id);
            $from = $appointment->status;
            $now = Carbon::now('UTC');
            $isLapsed = $from === AppointmentStatus::Pending && $appointment->pending_expires_at !== null && $appointment->pending_expires_at->lessThanOrEqualTo($now);

            if ($action === 'confirm' && $isLapsed) {
                $this->move($actor, $appointment, AppointmentStatus::Expired, 'expired');

                return true;
            }
            if (! $from->canBecome($target)) {
                throw ValidationException::withMessages(['status' => __('This status change is not allowed.')]);
            }
            if ($action === 'expire' && ! $isLapsed) {
                throw ValidationException::withMessages(['status' => __('The hold has not lapsed yet.')]);
            }
            if ($action === 'no-show' && $appointment->starts_at->greaterThan($now)) {
                throw ValidationException::withMessages(['status' => __('A no-show can be recorded only after the start time.')]);
            }
            $this->move($actor, $appointment, $target, $event, $note);

            return false;
        }, 3);

        if ($lapsed) {
            throw ValidationException::withMessages(['status' => __('The hold has expired, so the appointment was expired.')]);
        }
    }

    public function archive(User $actor, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $id): void {
            $branch = $this->authorize($actor, $branch, Permission::ARCHIVE_APPOINTMENTS);
            $appointment = $this->find($branch, $id);
            if (! in_array($appointment->status, [AppointmentStatus::Cancelled, AppointmentStatus::NoShow, AppointmentStatus::Expired], true)) {
                throw ValidationException::withMessages(['appointment' => __('Only cancelled, no-show and expired appointments can be archived.')]);
            }
            foreach (self::DEPENDENTS as $table => $column) {
                if (Schema::hasTable($table) && (! Schema::hasColumn($table, $column) || DB::table($table)->where($column, $id)->exists())) {
                    throw ValidationException::withMessages(['appointment' => __('This appointment may still be in use.')]);
                }
            }
            if (! $appointment->delete()) {
                throw new RuntimeException('Appointment archive failed.');
            }
            $this->record($actor, $appointment, 'archived', []);
        }, 3);
    }

    public function restore(User $actor, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $id): void {
            $branch = $this->authorize($actor, $branch, Permission::RESTORE_APPOINTMENTS);
            $appointment = Appointment::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->onlyTrashed()->lockForUpdate()->findOrFail($id);
            if (! $appointment->restore()) {
                throw new RuntimeException('Appointment restore failed.');
            }
            $this->record($actor, $appointment, 'restored', []);
        }, 3);
    }

    /** Checks the actor against this exact branch (view plus the given permissions) and returns the branch as stored. */
    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        abort_if(array_diff([Permission::VIEW_APPOINTMENTS, ...$required], $this->access->permissions($actor, $branch)) !== [], 403);

        return $branch;
    }

    private function find(ClinicBranch $branch, int $id): Appointment
    {
        return Appointment::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->lockForUpdate()->findOrFail($id);
    }

    private function mayUseReason(User $actor, ClinicBranch $branch): bool
    {
        return in_array(Permission::REASON_APPOINTMENTS, $this->access->permissions($actor, $branch), true);
    }

    /**
     * The reason to store, refusing it when the actor lacks the reason permission.
     *
     * @param  array<string, mixed>  $validated
     */
    private function reason(User $actor, ClinicBranch $branch, array $validated): ?string
    {
        $reason = $validated['reason'] ?? null;
        if ($reason === null || $reason === '') {
            return null;
        }
        abort_unless($this->mayUseReason($actor, $branch), 403);

        return (string) $reason;
    }

    private function localStart(mixed $value, string $zone): Carbon
    {
        $start = is_string($value) ? Carbon::createFromFormat('Y-m-d H:i', $value, $zone) : false;
        if ($start === false) {
            throw ValidationException::withMessages(['starts_at_local' => __('Enter a valid start date and time.')]);
        }

        return $start->utc()->startOfMinute();
    }

    private function earlier(CarbonInterface $a, CarbonInterface $b): CarbonInterface
    {
        return $a->lessThan($b) ? $a : $b->copy();
    }

    private function stamp(?CarbonInterface $value): ?string
    {
        return $value?->copy()->utc()->format('Y-m-d H:i:s');
    }

    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof AppointmentStatus, $value instanceof AppointmentSource => $value->value,
            $value instanceof CarbonInterface => $this->stamp($value),
            default => (string) $value,
        };
    }

    /** Patients of the clinic that are active and visible at the branch. */
    private function visiblePatients(int $clinicId, int $branchId): \Illuminate\Database\Query\Builder
    {
        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');

        return DB::table('patients')->where('patients.clinic_id', $clinicId)->where('patients.status', 'active')
            ->where(fn ($q) => $q->where('patients.registered_at_branch_id', $branchId)->orWhereExists(
                fn ($grant) => $grant->selectRaw('1')->from('patient_branch_access as g')
                    ->whereColumn('g.patient_id', 'patients.id')->whereColumn('g.clinic_id', 'patients.clinic_id')
                    ->where('g.branch_id', $branchId)->where('g.grant_status', 'active')
                    ->where(fn ($open) => $open->whereNull('g.expires_at')->orWhere('g.expires_at', '>', $now))
            ));
    }

    private function assertPatient(ClinicBranch $branch, int $patientId): void
    {
        if (! $this->visiblePatients((int) $branch->clinic_id, (int) $branch->getKey())->where('patients.id', $patientId)->exists()) {
            throw ValidationException::withMessages(['patient_id' => __('Select an active patient of this branch.')]);
        }
    }

    private function assertRoom(ClinicBranch $branch, ?int $roomId): void
    {
        if ($roomId !== null && ! $this->rooms->usable((int) $branch->clinic_id, (int) $branch->getKey(), $roomId)) {
            throw ValidationException::withMessages(['room_id' => __('Select an active room of this branch.')]);
        }
    }

    /** Whether a blocking appointment of the dentist or room touches [start, end), widened by a buffer. */
    private function taken(string $column, int $value, int $clinicId, CarbonInterface $start, CarbonInterface $end, int $buffer, ?int $ignoreId): bool
    {
        $blocking = array_map(fn (AppointmentStatus $s): string => $s->value, array_values(array_filter(AppointmentStatus::cases(), fn (AppointmentStatus $s): bool => $s->blocks())));

        return Appointment::query()->where('clinic_id', $clinicId)->where($column, $value)->whereIn('status', $blocking)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('starts_at', '<', $end->copy()->utc()->addMinutes($buffer)->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', $start->copy()->utc()->subMinutes($buffer)->format('Y-m-d H:i:s'))
            ->exists();
    }

    private function buffer(ClinicBranch $branch): int
    {
        return (int) (DB::table('branch_settings')->where('branch_id', $branch->getKey())->value('booking_buffer_minutes')
            ?? DB::table('clinic_settings')->where('clinic_id', $branch->clinic_id)->value('appointment_buffer_minutes') ?? 0);
    }

    private function roomChecks(ClinicBranch $branch): bool
    {
        return (bool) (DB::table('branch_settings')->where('branch_id', $branch->getKey())->value('room_conflict_checks') ?? true);
    }

    /** The dentist, service, room, schedule, slot grid and overlap rules. Returns the end time (UTC). */
    private function assertBookable(ClinicBranch $branch, int $dentistId, int $serviceId, ?int $roomId, CarbonInterface $start, ?int $minutes, bool $walkIn, ?int $ignoreId, string $zone): CarbonInterface
    {
        $clinicId = (int) $branch->clinic_id;
        $local = $start->copy()->setTimezone($zone);
        $date = $local->format('Y-m-d');

        $dentistOk = DB::table('dentists')->where('clinic_id', $clinicId)->where('id', $dentistId)->where('professional_status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('dentist_branch_assignments as a')->whereColumn('a.dentist_id', 'dentists.id')
                ->where('a.branch_id', $branch->getKey())->where('a.status', 'active')->where('a.starts_on', '<=', $date)
                ->where(fn ($open) => $open->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $date)))->exists();
        if (! $dentistOk) {
            throw ValidationException::withMessages(['dentist_id' => __('The dentist must be active and assigned to this branch on that date.')]);
        }
        $service = DB::table('clinic_services')->where('clinic_id', $clinicId)->where('id', $serviceId)->where('is_active', 1)->first(['default_duration_minutes']);
        if ($service === null) {
            throw ValidationException::withMessages(['clinic_service_id' => __('Select an active service.')]);
        }
        $this->assertRoom($branch, $roomId);

        $schedule = DB::table('dentist_schedules')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->getKey(), 'dentist_id' => $dentistId,
            'weekday' => $local->isoWeekday(), 'status' => 'active'])->whereNull('deleted_at')
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->where('starts_at_local', '<=', $local->format('H:i'))->where('ends_at_local', '>', $local->format('H:i'))->first();
        if ($schedule === null && ! $walkIn) {
            throw ValidationException::withMessages(['starts_at_local' => __('The dentist has no active schedule at that time.')]);
        }

        $length = $minutes ?? ($service->default_duration_minutes !== null ? (int) $service->default_duration_minutes : null);
        if ($schedule !== null && ! $walkIn) {
            $slot = (int) $schedule->slot_minutes;
            $length = $length === null ? $slot : ($minutes === null ? (int) (ceil($length / $slot) * $slot) : $length);
            $offset = $this->minutesOfDay($local->format('H:i')) - $this->minutesOfDay((string) $schedule->starts_at_local);
            if ($offset % $slot !== 0 || $length % $slot !== 0) {
                throw ValidationException::withMessages(['starts_at_local' => __('The start and length must follow the slot grid of the schedule.')]);
            }
            if ($this->minutesOfDay($local->format('H:i')) + $length > $this->minutesOfDay((string) $schedule->ends_at_local)) {
                throw ValidationException::withMessages(['starts_at_local' => __('The appointment must end within the dentist\'s schedule.')]);
            }
        }
        $end = $start->copy()->addMinutes($length ?? self::DEFAULT_LENGTH_MINUTES);

        if ($this->taken('dentist_id', $dentistId, $clinicId, $start, $end, $walkIn ? 0 : $this->buffer($branch), $ignoreId)) {
            throw ValidationException::withMessages(['starts_at_local' => __('This time is not free for the dentist.')]);
        }
        if ($roomId !== null && $this->roomChecks($branch) && $this->taken('room_id', $roomId, $clinicId, $start, $end, 0, $ignoreId)) {
            throw ValidationException::withMessages(['room_id' => __('This room is already booked at that time.')]);
        }

        return $end;
    }

    private function minutesOfDay(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** Expires the branch's lapsed pending holds and audits each, so they stop holding time. */
    private function expireLapsed(User $actor, ClinicBranch $branch): void
    {
        $lapsed = Appointment::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->where('status', AppointmentStatus::Pending->value)
            ->where('pending_expires_at', '<=', Carbon::now('UTC')->format('Y-m-d H:i:s'))->lockForUpdate()->get();
        foreach ($lapsed as $appointment) {
            $this->move($actor, $appointment, AppointmentStatus::Expired, 'expired');
        }
    }

    private function move(User $actor, Appointment $appointment, AppointmentStatus $target, string $event, ?string $note = null): void
    {
        $from = $appointment->status;
        $appointment->forceFill(['status' => $target, 'pending_expires_at' => null]);
        $this->persist($appointment);
        $this->record($actor, $appointment, $event, ['status' => [$from->value, $target->value]]);
        $this->recordEvent($actor, $appointment, $from, $target, $note);
    }

    /**
     * Appends the status history row for a booking (no previous status) or a move, right after the change and in the
     * same transaction, with its signed audit event. The database refuses a row that does not continue the history.
     * The note is private: it is stored but never audited.
     */
    private function recordEvent(User $actor, Appointment $appointment, ?AppointmentStatus $from, AppointmentStatus $to, ?string $note): void
    {
        $event = new AppointmentEvent;
        $event->forceFill([
            'clinic_id' => $appointment->clinic_id, 'branch_id' => $appointment->branch_id, 'appointment_id' => $appointment->getKey(),
            'previous_status' => $from, 'new_status' => $to, 'actor_user_id' => $actor->getKey(),
            'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'), 'note' => $note,
        ]);
        if (! $event->save()) {
            throw new RuntimeException('Appointment event save failed.');
        }
        $id = $this->audit->record('appointment_event.created', 'appointment_event', $event->getKey(), $actor, clinicId: (int) $appointment->clinic_id);
        $this->audit->recordChanges($id, [
            'branch_id' => [null, (string) $appointment->branch_id], 'appointment_id' => [null, (string) $appointment->getKey()],
            'previous_status' => [null, $from?->value], 'new_status' => [null, $to->value],
        ]);
    }

    private function persist(Appointment $appointment): void
    {
        try {
            if (! $appointment->save()) {
                throw new RuntimeException('Appointment save failed.');
            }
        } catch (QueryException $error) {
            $message = $error->getMessage();
            if (str_contains($message, 'overlaps another appointment of the dentist')) {
                throw ValidationException::withMessages(['starts_at_local' => __('This time is not free for the dentist.')]);
            }
            if (str_contains($message, 'overlaps another appointment in the room')) {
                throw ValidationException::withMessages(['room_id' => __('This room is already booked at that time.')]);
            }

            throw $error;
        }
    }

    /**
     * Ids, status names and times only; the reason is only ever recorded as "changed".
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $changes
     */
    private function record(User $actor, Appointment $appointment, string $event, array $changes): void
    {
        $eventId = $this->audit->record('appointment.'.$event, 'appointment', $appointment->getKey(), $actor, clinicId: (int) $appointment->clinic_id);
        $this->audit->recordChanges($eventId, ['branch_id' => [null, (string) $appointment->branch_id], 'appointment_no' => [null, $appointment->appointment_no], ...$changes]);
    }
}
