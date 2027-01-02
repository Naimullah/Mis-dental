<?php

namespace App\Services\DentistSchedules;

use App\Enums\BranchStatus;
use App\Enums\DentistScheduleStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\DentistSchedules\DentistSchedule;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use App\Services\ClinicRooms\ClinicRoomService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Weekly periods of dentists at one branch. Every operation needs an active membership of that branch granting the
 * view permission and the matching action permission; every query is limited to that clinic and branch (only the
 * overlap check looks at the dentist's other branches, and it never reveals them). A schedule is created inactive;
 * activate and deactivate are the only status changes; only an inactive schedule can be archived, and restore returns
 * it inactive. Checked on every write: the dentist is active and assigned at this branch over the whole period, the
 * room (if any) is usable in this branch, and the period lies inside one branch shift when the branch has hours for
 * that weekday. Overlap with another active period is checked whenever the result would be active.
 */
final class DentistScheduleService
{
    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly AuditTrail $audit,
        private readonly ClinicRoomService $rooms,
    ) {}

    /** @return Builder<DentistSchedule> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $branch = $this->authorize($actor, $branch);

        return DentistSchedule::forBranch((int) $branch->clinic_id, (int) $branch->getKey());
    }

    /**
     * Dentists with an active assignment at this branch and usable rooms of this branch, for the form pickers.
     *
     * @return array{dentists: list<array{id: int, name: string}>, rooms: list<array{id: int, code: string, name: string}>}
     */
    public function options(User $actor, ClinicBranch $branch): array
    {
        $branch = $this->authorize($actor, $branch);
        abort_unless(array_intersect([Permission::CREATE_DENTIST_SCHEDULES, Permission::UPDATE_DENTIST_SCHEDULES], $this->access->permissions($actor, $branch)) !== [], 403);

        $dentists = [];
        $people = DB::table('dentists as d')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.clinic_id', $branch->clinic_id)->where('d.professional_status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('dentist_branch_assignments as a')
                ->whereColumn('a.dentist_id', 'd.id')->where('a.branch_id', $branch->getKey())->where('a.status', 'active'))
            ->orderBy('e.last_name')->orderBy('e.first_name')->orderBy('d.id')
            ->get(['d.id', 'e.first_name', 'e.last_name']);
        foreach ($people as $row) {
            $dentists[] = ['id' => (int) $row->id, 'name' => trim($row->first_name.' '.$row->last_name)];
        }
        $rooms = [];
        $rows = DB::table('clinic_rooms')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())
            ->where('is_active', 1)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']);
        foreach ($rows as $row) {
            $rooms[] = ['id' => (int) $row->id, 'code' => (string) $row->code, 'name' => (string) $row->name];
        }

        return ['dentists' => $dentists, 'rooms' => $rooms];
    }

    /** @param array<string, mixed> $validated Input validated by DentistScheduleRequest. */
    public function create(User $actor, ClinicBranch $branch, array $validated): DentistSchedule
    {
        return DB::transaction(function () use ($actor, $branch, $validated): DentistSchedule {
            $branch = $this->authorize($actor, $branch, Permission::CREATE_DENTIST_SCHEDULES);
            $schedule = new DentistSchedule;
            $schedule->forceFill([
                'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->getKey(),
                'dentist_id' => (int) ($validated['dentist_id'] ?? 0), 'weekday' => (int) ($validated['weekday'] ?? 0),
                'status' => DentistScheduleStatus::Inactive,
            ]);
            $schedule->fill($this->editable($validated));
            $this->assertSchedulable($branch, $schedule);
            $this->persist($schedule);
            $this->record($actor, $schedule, 'created', [
                'dentist_id' => [null, (string) $schedule->dentist_id], 'weekday' => [null, (string) $schedule->weekday],
                ...$this->values($schedule, ['starts_at_local', 'ends_at_local', 'slot_minutes', 'effective_from', 'effective_to', 'room_id']),
                'status' => [null, 'inactive'],
            ]);

            return $schedule;
        }, 3);
    }

    /** @param array<string, mixed> $validated Input validated by DentistScheduleRequest. */
    public function update(User $actor, ClinicBranch $branch, int $id, array $validated): DentistSchedule
    {
        return DB::transaction(function () use ($actor, $branch, $id, $validated): DentistSchedule {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_DENTIST_SCHEDULES);
            $schedule = $this->find($branch, $id);
            $schedule->fill($this->editable($validated));
            $changes = [];
            foreach (array_keys($schedule->getDirty()) as $field) {
                $changes[$field] = [$this->text($schedule->getOriginal($field)), $this->text($schedule->getAttribute($field))];
            }
            if ($changes === []) {
                return $schedule;
            }
            if (array_key_exists('effective_from', $changes) && (string) $schedule->getOriginal('effective_from') <= now()->toDateString()) {
                throw ValidationException::withMessages(['effective_from' => __('The start date of a period that has started cannot change.')]);
            }
            $this->assertSchedulable($branch, $schedule);
            $this->persist($schedule);
            $this->record($actor, $schedule, 'updated', $changes);

            return $schedule;
        }, 3);
    }

    public function activate(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->change($actor, $branch, $id, DentistScheduleStatus::Active, 'activated');
    }

    public function deactivate(User $actor, ClinicBranch $branch, int $id): void
    {
        $this->change($actor, $branch, $id, DentistScheduleStatus::Inactive, 'deactivated');
    }

    public function archive(User $actor, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $id): void {
            $branch = $this->authorize($actor, $branch, Permission::ARCHIVE_DENTIST_SCHEDULES);
            $schedule = $this->find($branch, $id);
            if ($schedule->status !== DentistScheduleStatus::Inactive) {
                throw ValidationException::withMessages(['schedule' => __('Make the schedule inactive before archiving it.')]);
            }
            if (! $schedule->delete()) {
                throw new RuntimeException('Dentist schedule archive failed.');
            }
            $this->record($actor, $schedule, 'archived', []);
        }, 3);
    }

    public function restore(User $actor, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $branch, $id): void {
            $branch = $this->authorize($actor, $branch, Permission::RESTORE_DENTIST_SCHEDULES);
            $schedule = DentistSchedule::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->onlyTrashed()->lockForUpdate()->findOrFail($id);
            $this->assertSchedulable($branch, $schedule, false);
            if (! $schedule->restore()) {
                throw new RuntimeException('Dentist schedule restore failed.');
            }
            $this->record($actor, $schedule, 'restored', []);
        }, 3);
    }

    private function change(User $actor, ClinicBranch $branch, int $id, DentistScheduleStatus $target, string $event): void
    {
        DB::transaction(function () use ($actor, $branch, $id, $target, $event): void {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_DENTIST_SCHEDULES);
            $schedule = $this->find($branch, $id);
            $from = $schedule->status;
            if (! $from->canBecome($target)) {
                throw ValidationException::withMessages(['status' => __('This status change is not allowed.')]);
            }
            $schedule->forceFill(['status' => $target]);
            $this->assertSchedulable($branch, $schedule);
            $this->persist($schedule);
            $this->record($actor, $schedule, $event, ['status' => [$from->value, $target->value]]);
        }, 3);
    }

    /**
     * Checks the actor against this exact branch and returns the branch as stored. Memberships of suspended or closed
     * branches are not effective (BranchMembershipAccess), so such a branch takes no new or changed schedules.
     */
    public function timeOff(User $actor, ClinicBranch $branch): array
    {
        $branch = $this->authorize($actor, $branch);
        $zone = $branch->time_zone ?: 'UTC';

        return DB::table('dentist_time_off as l')
            ->join('dentists as d', fn ($j) => $j->on('d.clinic_id', 'l.clinic_id')->on('d.id', 'l.dentist_id'))
            ->join('employees as e', fn ($j) => $j->on('e.clinic_id', 'l.clinic_id')->on('e.id', 'd.employee_id'))
            ->where('l.clinic_id', $branch->clinic_id)->where('l.branch_id', $branch->id)
            ->where('l.approval_status', '<>', 'cancelled')->where('l.ends_at', '>', now('UTC'))->orderBy('l.starts_at')
            ->get(['l.id', 'l.approval_status', 'l.starts_at', 'l.ends_at', 'e.first_name', 'e.last_name'])
            ->map(function ($row) use ($zone) {
                foreach (['starts_at', 'ends_at'] as $field) {
                    $row->$field = \Illuminate\Support\Carbon::parse($row->$field, 'UTC')->setTimezone($zone)->format('Y-m-d H:i');
                }

                return $row;
            })->all();
    }

    public function changeTimeOff(User $actor, ClinicBranch $branch, ?int $id, string $next, array $data = []): void
    {
        DB::transaction(function () use ($actor, $branch, $id, $next, $data): void {
            $branch = $this->authorize($actor, $branch, $id ? Permission::UPDATE_DENTIST_SCHEDULES : Permission::CREATE_DENTIST_SCHEDULES);
            if ($branch->status === BranchStatus::Closed) {
                throw ValidationException::withMessages(['schedule' => __('A closed branch takes no schedule changes.')]);
            }
            $scope = ['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id];
            $zone = $branch->time_zone ?: 'UTC';
            $before = null;
            if ($id) {
                $leave = DB::table('dentist_time_off')->where($scope)->where('id', $id)->lockForUpdate()->firstOrFail();
                $before = $leave->approval_status;
                if ($before === 'cancelled' || $before === $next || ! in_array($next, ['approved', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['schedule' => __('This status change is not allowed.')]);
                }
                $dentist = $leave->dentist_id;
                $start = \Carbon\CarbonImmutable::parse($leave->starts_at, 'UTC');
                $end = \Carbon\CarbonImmutable::parse($leave->ends_at, 'UTC');
            } else {
                abort_unless($next === 'pending', 422);
                $dentist = (int) $data['dentist_id'];
                $start = \App\Support\BranchLocalTime::toUtc($zone, $data['starts_at_local'], 'starts_at_local');
                $end = \App\Support\BranchLocalTime::toUtc($zone, $data['ends_at_local'], 'ends_at_local');
            }
            $scope['dentist_id'] = $dentist;
            if ($next !== 'cancelled') {
                $active = DB::table('dentists')->where(['id' => $dentist, 'clinic_id' => $branch->clinic_id, 'professional_status' => 'active'])
                    ->lockForUpdate()->first();
                if (! $active || $end <= $start || $end->isPast()
                    || ! DB::table('dentist_branch_assignments')->where($scope)->where('status', 'active')
                        ->where('starts_on', '<=', $start->setTimezone($zone)->toDateString())
                        ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $end->subSecond()->setTimezone($zone)->toDateString()))->exists()
                    || DB::table('dentist_time_off')->where($scope)->when($id, fn ($q) => $q->where('id', '<>', $id))
                        ->where('approval_status', '<>', 'cancelled')->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists()) {
                    throw ValidationException::withMessages(['schedule' => __('Check the assignment and time off dates.')]);
                }
            }

            if ($id) {
                DB::table('dentist_time_off')->where($scope)->where('id', $id)->update(['approval_status' => $next]
                    + ($next === 'approved' ? ['approved_by' => $actor->id] : []));
            } else {
                $id = DB::table('dentist_time_off')->insertGetId($scope + ['created_by' => $actor->id,
                    'starts_at' => $start, 'ends_at' => $end, 'reason' => $data['reason'] ?? null]);
            }
            $log = $this->audit->record('dentist_time_off.'.$next, 'dentist_time_off', $id, $actor, clinicId: $branch->clinic_id, branchId: $branch->id);
            $this->audit->recordChanges($log, ['approval_status' => [$before, $next], 'dentist_id' => [null, (string) $dentist]]);
        }, 3);
    }

    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        abort_if(array_diff([Permission::VIEW_DENTIST_SCHEDULES, ...$required], $this->access->permissions($actor, $branch)) !== [], 403);

        return $branch;
    }

    private function find(ClinicBranch $branch, int $id): DentistSchedule
    {
        return DentistSchedule::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->lockForUpdate()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function editable(array $validated): array
    {
        return array_intersect_key($validated, array_flip(['starts_at_local', 'ends_at_local', 'slot_minutes', 'effective_from', 'effective_to', 'room_id']));
    }

    /** The rules of decisions C to E; each failure is a validation error that names the field, never another branch's data. */
    private function assertSchedulable(ClinicBranch $branch, DentistSchedule $schedule, bool $checkOverlap = true): void
    {
        $clinicId = (int) $branch->clinic_id;
        $from = (string) $schedule->effective_from;
        $to = $schedule->effective_to === null ? null : (string) $schedule->effective_to;
        $start = (string) $schedule->starts_at_local;
        $end = (string) $schedule->ends_at_local;

        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['schedule' => __('A closed branch takes no schedule changes.')]);
        }
        $dentist = DB::table('dentists')->where('clinic_id', $clinicId)->where('id', $schedule->dentist_id)->first(['id', 'professional_status']);
        $assigned = $dentist !== null && DB::table('dentist_branch_assignments')
            ->where('clinic_id', $clinicId)->where('dentist_id', $dentist->id)->where('branch_id', $branch->getKey())
            ->where('status', 'active')->where('starts_on', '<=', $from)
            ->where(fn ($q) => $q->whereNull('ends_on')->when($to !== null, fn ($w) => $w->orWhere('ends_on', '>=', $to)))
            ->exists();
        if ($dentist === null || $dentist->professional_status !== 'active' || ! $assigned) {
            throw ValidationException::withMessages(['dentist_id' => __('The dentist must be active and assigned to this branch for the whole period.')]);
        }
        if ($schedule->room_id !== null && ! $this->rooms->usable($clinicId, (int) $branch->getKey(), (int) $schedule->room_id)) {
            throw ValidationException::withMessages(['room_id' => __('Select an active room of this branch.')]);
        }
        $shifts = DB::table('branch_working_hours')->where('clinic_id', $clinicId)->where('branch_id', $branch->getKey())->where('weekday', $schedule->weekday - 1);
        if ((clone $shifts)->exists() && ! (clone $shifts)->where('opens_at', '<=', $start)->where('closes_at', '>=', $end)->exists()) {
            throw ValidationException::withMessages(['starts_at_local' => __('The period must lie inside one working shift of the branch.')]);
        }
        if ($checkOverlap && $schedule->status === DentistScheduleStatus::Active && $this->overlaps($schedule, $clinicId, $from, $to, $start, $end)) {
            throw ValidationException::withMessages(['schedule' => __('This period overlaps another active period of the dentist.')]);
        }
    }

    private function overlaps(DentistSchedule $schedule, int $clinicId, string $from, ?string $to, string $start, string $end): bool
    {
        return DentistSchedule::query()->where('clinic_id', $clinicId)->where('dentist_id', $schedule->dentist_id)
            ->where('weekday', $schedule->weekday)->where('status', 'active')
            ->when($schedule->exists, fn ($q) => $q->whereKeyNot($schedule->getKey()))
            ->where('starts_at_local', '<', $end)->where('ends_at_local', '>', $start)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('effective_from', '<=', $to))
            ->exists();
    }

    private function persist(DentistSchedule $schedule): void
    {
        try {
            if (! $schedule->save()) {
                throw new RuntimeException('Dentist schedule save failed.');
            }
        } catch (QueryException $error) {
            if (str_contains($error->getMessage(), 'overlaps another active period')) {
                throw ValidationException::withMessages(['schedule' => __('This period overlaps another active period of the dentist.')]);
            }

            throw $error;
        }
    }

    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof DentistScheduleStatus => $value->value,
            default => (string) $value,
        };
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function values(DentistSchedule $schedule, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = [null, $this->text($schedule->getAttribute($field))];
        }

        return $out;
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Field names, ids, weekday, times and dates only. */
    private function record(User $actor, DentistSchedule $schedule, string $event, array $changes): void
    {
        $eventId = $this->audit->record('dentist_schedule.'.$event, 'dentist_schedule', $schedule->getKey(), $actor, clinicId: (int) $schedule->clinic_id, branchId: (int) $schedule->branch_id);
        $this->audit->recordChanges($eventId, ['branch_id' => [null, (string) $schedule->branch_id], ...$changes]);
    }
}
