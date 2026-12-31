<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentHoldStatus;
use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentHold;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Policies\AppointmentHoldPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\ClinicRooms\ClinicRoomService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

final class AppointmentHoldService
{
    use ChecksAppointmentSlots, RecordsAppointmentHolds;

    public function __construct(
        private readonly AppointmentHoldPolicy $policy,
        private readonly AppointmentHoldProof $proof,
        private readonly AppointmentService $appointments,
        private readonly AuditTrail $audit,
        private readonly ClinicRoomService $rooms,
    ) {}

    private function authorize(User $actor, ClinicBranch $branch, string $action): ClinicBranch
    {
        $current = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        $this->policy->authorize($actor, $current, $action);

        return $current;
    }

    /** @return Builder<AppointmentHold> */
    private function scoped(ClinicBranch $branch): Builder
    {
        return AppointmentHold::forBranch((int) $branch->clinic_id, (int) $branch->getKey());
    }

    /** @return array<string, mixed> */
    public function options(User $actor, ClinicBranch $branch, ?string $term): array
    {
        $branch = $this->authorize($actor, $branch, 'view');
        $can = $this->policy->abilities($actor, $branch);
        abort_unless($can['create'] || $can['convert'], 403);
        $options = $this->slotOptions($branch, $term);

        return [
            'patients' => $can['create'] ? $options['patients'] : [],
            'dentists' => $can['create'] ? $options['dentists'] : [],
            'rooms' => $can['create'] ? $options['rooms'] : [],
            'services' => $can['convert'] ? $options['services'] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listing(User $actor, ClinicBranch $branch, array $filters): array
    {
        $branch = $this->authorize($actor, $branch, 'view');
        $can = $this->policy->abilities($actor, $branch);
        $zone = $this->zone($branch);
        $patients = $this->visiblePatients((int) $branch->clinic_id, (int) $branch->id)
            ->select(['id', 'patient_no', 'first_name', 'last_name']);
        $query = $this->scoped($branch)
            ->joinSub($patients, 'p', 'p.id', '=', 'appointment_holds.patient_id')
            ->join('dentists as d', 'd.id', '=', 'appointment_holds.dentist_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->leftJoin('clinic_rooms as r', 'r.id', '=', 'appointment_holds.room_id')
            ->select(['appointment_holds.id', 'appointment_holds.status', 'appointment_holds.starts_at',
                'appointment_holds.ends_at', 'appointment_holds.expires_at', 'appointment_holds.deleted_at',
                'p.patient_no', 'p.first_name as patient_first', 'p.last_name as patient_last',
                'e.first_name as dentist_first', 'e.last_name as dentist_last', 'r.code as room_code'])
            ->selectRaw('appointment_holds.expires_at <= CURRENT_TIMESTAMP AS due');
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('appointment_holds.status', $status);
        }
        if (($filters['date'] ?? null) !== null) {
            $day = Carbon::parse($filters['date'], $zone)->startOfDay();
            $query->where('appointment_holds.starts_at', '>=', $day->copy()->utc())
                ->where('appointment_holds.starts_at', '<', $day->addDay()->utc());
        }
        if (($term = trim($filters['q'] ?? '')) !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(p.patient_no LIKE ? ESCAPE '!' OR p.first_name LIKE ? ESCAPE '!' OR p.last_name LIKE ? ESCAPE '!'
                OR e.first_name LIKE ? ESCAPE '!' OR e.last_name LIKE ? ESCAPE '!' OR r.code LIKE ? ESCAPE '!')", array_fill(0, 6, $like));
        }
        $sort = match ($filters['sort'] ?? null) {
            'patient' => 'p.last_name',
            'dentist' => 'e.last_name',
            'expires_at' => 'appointment_holds.expires_at',
            'status' => 'appointment_holds.status',
            default => 'appointment_holds.starts_at',
        };
        $page = $query->orderBy($sort, $filters['dir'] ?? 'asc')->orderBy('appointment_holds.id')
            ->paginate($filters['per_page'] ?? 25)->appends($filters);
        $page->through(function (AppointmentHold $row) use ($zone, $can, $actor): array {
            $live = $row->status === AppointmentHoldStatus::Held && ! $row->getAttribute('due');

            return [
                'id' => $row->id, 'status' => $row->status->value, 'archived' => $row->trashed(),
                'patient_no' => $row->getAttribute('patient_no'),
                'patient' => trim($row->getAttribute('patient_first').' '.$row->getAttribute('patient_last')),
                'dentist' => trim($row->getAttribute('dentist_first').' '.$row->getAttribute('dentist_last')),
                'room_code' => $row->getAttribute('room_code'),
                'starts_at' => $row->starts_at->setTimezone($zone)->toIso8601String(),
                'ends_at' => $row->ends_at->setTimezone($zone)->toIso8601String(),
                'expires_at' => $row->expires_at->setTimezone($zone)->toIso8601String(),
                'due' => $row->status === AppointmentHoldStatus::Held && ! $live,
                'can_convert' => $live && $can['convert'] && $this->proof->has($actor, $row->id),
            ];
        });

        return ['holds' => $page, 'abilities' => $can, 'filters' => $filters, 'time_zone' => $zone];
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ClinicBranch $branch, array $data): AppointmentHold
    {
        $nonce = bin2hex(random_bytes(32));
        $hold = DB::transaction(function () use ($actor, $branch, $data, $nonce): AppointmentHold {
            $branch = $this->authorize($actor, $branch, 'create');
            $this->expireDueHolds($actor, $branch);
            $zone = $this->zone($branch);
            $start = $this->localStart($data['starts_at_local'], $zone);
            $now = now('UTC');
            if ($start->lte($now) || $start->copy()->setTimezone($zone)->format('Y-m-d H:i') !== $data['starts_at_local']) {
                throw ValidationException::withMessages(['starts_at_local' => __('Book a time in the future.')]);
            }
            $this->assertPatient($branch, (int) $data['patient_id']);
            $room = isset($data['room_id']) ? (int) $data['room_id'] : null;
            $end = $this->assertBookable($branch, (int) $data['dentist_id'], null, $room, $start,
                (int) $data['duration_minutes'], false, null, $zone);
            $expires = $now->addMinutes((int) ($data['hold_minutes'] ?? 30))->min($start);
            $hold = new AppointmentHold;
            $hold->forceFill([
                'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->getKey(),
                'patient_id' => (int) $data['patient_id'], 'dentist_id' => (int) $data['dentist_id'], 'room_id' => $room,
                'starts_at' => $start, 'ends_at' => $end, 'expires_at' => $expires, 'status' => AppointmentHoldStatus::Held,
                'hold_token_hash' => $this->proof->digest($actor, $nonce),
            ]);
            $this->persist($hold);
            $this->recordHold($actor, $hold, 'held', [
                'status' => [null, 'held'], 'patient_id' => [null, (string) $hold->patient_id],
                'dentist_id' => [null, (string) $hold->dentist_id], 'room_id' => [null, $room === null ? null : (string) $room],
                'starts_at' => [null, $start->toDateTimeString()], 'ends_at' => [null, $end->toDateTimeString()],
                'expires_at' => [null, $expires->toDateTimeString()],
            ]);

            return $hold;
        }, 3);
        $this->proof->remember($actor, $hold, $nonce);

        return $hold;
    }

    public function convert(User $actor, ClinicBranch $branch, int $id, int $serviceId): void
    {
        $this->transition($actor, $branch, $id, AppointmentHoldStatus::Converted, $serviceId);
    }

    public function release(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->transition($actor, $branch, $id, AppointmentHoldStatus::Released);
    }

    public function expire(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->transition($actor, $branch, $id, AppointmentHoldStatus::Expired);
    }

    private function transition(User $actor, ClinicBranch $branch, int $id, AppointmentHoldStatus $target, ?int $serviceId = null): void
    {
        $expired = DB::transaction(function () use ($actor, $branch, $id, $target, $serviceId): bool {
            $convert = $target === AppointmentHoldStatus::Converted;
            $branch = $this->authorize($actor, $branch, $convert ? 'convert' : 'update');
            $query = $this->scoped($branch)->select(['id', 'clinic_id', 'branch_id', 'status', 'patient_id',
                'dentist_id', 'room_id', 'starts_at', 'ends_at', 'expires_at'])->selectRaw('expires_at <= CURRENT_TIMESTAMP AS due');
            if ($convert) {
                $query->addSelect('hold_token_hash');
            }
            $hold = $query->lockForUpdate()->findOrFail($id);
            if (! $hold->status->canBecome($target) || ($target === AppointmentHoldStatus::Expired && ! $hold->getAttribute('due'))) {
                throw ValidationException::withMessages(['status' => __('This hold action is not allowed.')]);
            }
            if ($convert) {
                abort_unless($this->proof->matches($actor, $hold), 403);
            }
            $next = $hold->getAttribute('due') ? AppointmentHoldStatus::Expired : $target;
            $hold->status = $next;
            // Release the database slot inside this transaction. A failed booking rolls back the transition.
            $this->persist($hold);
            $changes = ['status' => ['held', $next->value]];
            if ($next === AppointmentHoldStatus::Converted) {
                $appointment = $this->bookHeldSlot($actor, $branch, $hold, (int) $serviceId);
                $changes['appointment_id'] = [null, (string) $appointment->id];
            }
            $this->recordHold($actor, $hold, $next->value, $changes);

            return $next !== $target;
        }, 3);
        $this->proof->forget($id);
        if ($expired) {
            throw ValidationException::withMessages(['status' => __('This hold has expired.')]);
        }
    }

    private function bookHeldSlot(User $actor, ClinicBranch $branch, AppointmentHold $hold, int $serviceId): Appointment
    {
        $appointment = $this->appointments->book($actor, $branch, [
            'clinic_service_id' => $serviceId, 'patient_id' => $hold->patient_id, 'dentist_id' => $hold->dentist_id,
            'room_id' => $hold->room_id, 'source' => 'staff', 'status' => 'confirmed',
            'starts_at_local' => $hold->starts_at->copy()->setTimezone($this->zone($branch))->format('Y-m-d H:i'),
            'duration_minutes' => (int) $hold->starts_at->diffInMinutes($hold->ends_at),
        ]);
        if (! $appointment->starts_at->eq($hold->starts_at) || ! $appointment->ends_at->eq($hold->ends_at)) {
            throw ValidationException::withMessages(['status' => __('The booking must match the held time.')]);
        }

        return $appointment;
    }

    private function persist(AppointmentHold $hold): void
    {
        try {
            if (! $hold->save()) {
                throw new RuntimeException('Appointment hold save failed.');
            }
        } catch (PDOException $error) {
            if (str_contains($error->getMessage(), 'Appointment slot is unavailable')) {
                throw ValidationException::withMessages(['starts_at_local' => __('This appointment slot is unavailable.')]);
            }
            if (str_contains($error->getMessage(), 'Invalid appointment hold transition') || str_contains($error->getMessage(), 'must start live')) {
                throw ValidationException::withMessages(['status' => __('This hold action is not allowed.')]);
            }
            throw new RuntimeException('Appointment hold save failed.');
        }
    }

    public function archive(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->archiveOrRestore($actor, $branch, $id, false);
    }

    public function restore(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->archiveOrRestore($actor, $branch, $id, true);
    }

    private function archiveOrRestore(User $actor, ClinicBranch $branch, int $id, bool $restore): void
    {
        DB::transaction(function () use ($actor, $branch, $id, $restore): void {
            $branch = $this->authorize($actor, $branch, 'update');
            $query = $this->scoped($branch);
            if ($restore) {
                $query->onlyTrashed();
            }
            $hold = $query->lockForUpdate()->findOrFail($id, ['id', 'clinic_id', 'branch_id', 'patient_id',
                'dentist_id', 'room_id', 'status', 'starts_at', 'ends_at', 'deleted_at']);
            if (! $hold->status->canArchive()
                || in_array($id, config("appointment_holds.held_ids.{$branch->clinic_id}", []), true)
                || in_array($hold->status->value, config("appointment_holds.protected_codes.{$branch->clinic_id}", []), true)) {
                throw ValidationException::withMessages(['status' => __('This hold is protected.')]);
            }
            if ($restore) {
                $this->assertPatient($branch, $hold->patient_id);
                $this->assertBookable($branch, $hold->dentist_id, null, $hold->room_id, $hold->starts_at,
                    (int) $hold->starts_at->diffInMinutes($hold->ends_at), false, null, $this->zone($branch));
            }
            $previous = $hold->getRawOriginal('deleted_at');
            if (! ($restore ? $hold->restore() : $hold->delete())) {
                throw new RuntimeException('Appointment hold archive change failed.');
            }
            $this->recordHold($actor, $hold, $restore ? 'restored' : 'archived', [
                'deleted_at' => [$previous, $hold->getRawOriginal('deleted_at')],
            ]);
        }, 3);
    }
}
