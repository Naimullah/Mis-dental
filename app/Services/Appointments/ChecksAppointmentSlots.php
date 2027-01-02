<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentHold;
use App\Models\Branches\ClinicBranch;
use App\Support\BranchLocalTime;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Private to the two scheduling services. Both authorize the branch before checking or offering slots. */
trait ChecksAppointmentSlots
{
    private const DEFAULT_LENGTH_MINUTES = 30;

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
    private function slotOptions(ClinicBranch $branch, ?string $term): array
    {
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

    private function localStart(mixed $value, string $zone): Carbon
    {
        return Carbon::instance(BranchLocalTime::toUtc($zone, is_string($value) ? $value : '', 'starts_at_local'));
    }

    private function assertBranchOpen(ClinicBranch $branch, CarbonInterface $start, CarbonInterface $end, string $field, int $dentist): void
    {
        if (DB::table('dentist_time_off')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id,
            'dentist_id' => $dentist, 'approval_status' => 'approved'])
            ->where('starts_at', '<', $end->copy()->utc())->where('ends_at', '>', $start->copy()->utc())->exists()) {
            throw ValidationException::withMessages([$field => __('The dentist has approved time off during this appointment.')]);
        }
        // Both intervals are stored in UTC. Touching a boundary is allowed.
        if ($branch->closures()->where('clinic_id', $branch->clinic_id)
            ->where('starts_at', '<', $end->copy()->utc())
            ->where('ends_at', '>', $start->copy()->utc())->exists()) {
            throw ValidationException::withMessages([$field => __('The branch is closed during this appointment.')]);
        }
    }

    /** Patients of the clinic that are active and visible at the branch. */
    private function visiblePatients(int $clinicId, int $branchId): Builder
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
    private function taken(string $column, int $value, ClinicBranch $branch, CarbonInterface $start, CarbonInterface $end, int $buffer, ?int $ignoreId): bool
    {
        $clinicId = (int) $branch->clinic_id;
        $branchId = (int) $branch->getKey();
        $blocking = array_map(fn (AppointmentStatus $s): string => $s->value, array_values(array_filter(AppointmentStatus::cases(), fn (AppointmentStatus $s): bool => $s->blocks())));

        $before = $end->copy()->utc()->addMinutes($buffer)->format('Y-m-d H:i:s');
        $after = $start->copy()->utc()->subMinutes($buffer)->format('Y-m-d H:i:s');
        $appointments = Appointment::query()->where('clinic_id', $clinicId)->where($column, $value)->whereIn('status', $blocking)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where(fn ($q) => $q->where('status', '<>', AppointmentStatus::Pending->value)
                ->orWhere('pending_expires_at', '>', now('UTC')))
            ->where('starts_at', '<', $before)->where('ends_at', '>', $after);
        $holds = Schema::hasTable('appointment_holds') ? AppointmentHold::query()->where('clinic_id', $clinicId)
            ->where($column, $value)->where('status', 'held')->whereRaw('expires_at > CURRENT_TIMESTAMP')
            ->where('starts_at', '<', $before)->where('ends_at', '>', $after) : null;

        if ($column === 'room_id') {
            return $appointments->where('branch_id', $branchId)->exists()
                || ($holds !== null && $holds->where('branch_id', $branchId)->exists());
        }

        // Ask only whether this branch's assigned dentist is busy. Across branches the database returns
        // no booking details, including when a buffer alone prevents the next appointment.
        return DB::table('dentist_branch_assignments')
            ->where(['clinic_id' => $clinicId, 'branch_id' => $branchId, 'dentist_id' => $value, 'status' => 'active'])
            ->where(function (Builder $busy) use ($appointments, $holds): void {
                $busy->whereExists($appointments->selectRaw('1')->toBase());
                if ($holds !== null) {
                    $busy->orWhereExists($holds->selectRaw('1')->toBase());
                }
            })->exists();
    }

    private function buffer(ClinicBranch $branch): int
    {
        return (int) (DB::table('branch_settings')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->value('booking_buffer_minutes')
            ?? DB::table('clinic_settings')->where('clinic_id', $branch->clinic_id)->value('appointment_buffer_minutes') ?? 0);
    }

    private function roomChecks(ClinicBranch $branch): bool
    {
        return (bool) (DB::table('branch_settings')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->value('room_conflict_checks') ?? true);
    }

    /** The dentist, service, room, schedule, slot grid and overlap rules. Returns the end time (UTC). */
    private function assertBookable(ClinicBranch $branch, int $dentistId, ?int $serviceId, ?int $roomId, CarbonInterface $start, ?int $minutes, bool $walkIn, ?int $ignoreId, string $zone): CarbonInterface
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
        $service = $serviceId === null ? null : DB::table('clinic_services')->where('clinic_id', $clinicId)->where('id', $serviceId)->where('is_active', 1)->first(['default_duration_minutes']);
        if ($serviceId !== null && $service === null) {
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

        $length = $minutes ?? ($service?->default_duration_minutes !== null ? (int) $service->default_duration_minutes : null);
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
        $this->assertBranchOpen($branch, $start, $end, 'starts_at_local', $dentistId);

        if ($this->taken('dentist_id', $dentistId, $branch, $start, $end, $walkIn ? 0 : $this->buffer($branch), $ignoreId)) {
            throw ValidationException::withMessages(['starts_at_local' => __('This time is not free for the dentist.')]);
        }
        if ($roomId !== null && $this->roomChecks($branch) && $this->taken('room_id', $roomId, $branch, $start, $end, 0, $ignoreId)) {
            throw ValidationException::withMessages(['room_id' => __('This room is already booked at that time.')]);
        }

        return $end;
    }

    private function minutesOfDay(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
