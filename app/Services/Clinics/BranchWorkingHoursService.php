<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\BranchWorkingHour;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class BranchWorkingHoursService
{
    public const MAX_SHIFTS_PER_DAY = 4;

    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Replace the whole weekly schedule of a branch. Shifts are numbered 1.. per weekday in time
     * order. An unchanged schedule writes nothing and is not audited.
     *
     * @param  list<array{weekday: int, opens_at: string, closes_at: string}>  $shifts
     */
    public function replace(User $actor, Clinic $clinic, ClinicBranch $branch, array $shifts): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_WORKING_HOURS);
        $week = $this->normalize($shifts);

        DB::transaction(function () use ($actor, $clinic, $branch, $week): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }
            $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
            if ($branch->status === BranchStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
            }

            $current = $branch->workingHours()->orderBy('weekday')->orderBy('shift_no')->get(['weekday', 'shift_no', 'opens_at', 'closes_at'])
                ->map(fn (BranchWorkingHour $row): array => $row->only(['weekday', 'shift_no', 'opens_at', 'closes_at']))->all();
            if ($current === $week) {
                return;
            }

            $branch->workingHours()->delete();
            foreach ($week as $row) {
                $shift = $branch->workingHours()->make($row);
                $shift->clinic_id = $clinic->id;
                $shift->save();
            }
            $this->audit->record('branch.working_hours_updated', 'branch_working_hours', $branch->id, $actor, clinicId: $clinic->id);
        });
    }

    /**
     * Sort, number and validate shifts: at most four per weekday, none overlapping or touching.
     *
     * @return list<array{weekday: int, shift_no: int, opens_at: string, closes_at: string}>
     */
    private function normalize(array $shifts): array
    {
        $byDay = [];
        foreach ($shifts as $shift) {
            $byDay[(int) $shift['weekday']][] = ['opens_at' => $shift['opens_at'], 'closes_at' => $shift['closes_at']];
        }
        ksort($byDay);

        $week = [];
        foreach ($byDay as $weekday => $day) {
            usort($day, fn (array $a, array $b): int => [$a['opens_at'], $a['closes_at']] <=> [$b['opens_at'], $b['closes_at']]);
            if (count($day) > self::MAX_SHIFTS_PER_DAY) {
                throw ValidationException::withMessages(['shifts' => __('A day can have at most :count shifts.', ['count' => self::MAX_SHIFTS_PER_DAY])]);
            }
            foreach ($day as $index => $shift) {
                if ($shift['closes_at'] <= $shift['opens_at']) {
                    throw ValidationException::withMessages(['shifts' => __('A shift must close later the same day. Record time after midnight as a shift on the next day.')]);
                }
                if ($index > 0 && $shift['opens_at'] <= $day[$index - 1]['closes_at']) {
                    throw ValidationException::withMessages(['shifts' => __('Shifts on the same day must not overlap or touch. Merge them into one shift.')]);
                }
                $week[] = ['weekday' => $weekday, 'shift_no' => $index + 1, ...$shift];
            }
        }

        return $week;
    }
}
