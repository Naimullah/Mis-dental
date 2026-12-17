<?php

namespace Database\Seeders\DentistSchedules;

use App\Models\DentistSchedules\DentistSchedule;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: weekly periods for the demo dentist of each demo clinic at that clinic's main branch.
 * Saturday to Thursday mornings (ROOM-01), Saturday to Wednesday afternoons (ROOM-02) and one inactive short Thursday
 * block (Thursday is a half day at the demo branches); Friday is off. Local/testing only; idempotent by dentist, weekday, start time and start date including
 * archived rows; a signed console audit per insert; the whole batch rolls back if audit storage fails.
 * A period outside the branch working hours of that weekday is skipped, as are missing dentists, assignments or
 * closed branches; a missing or unusable room is left empty.
 * Run with: php artisan db:seed --class="Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder"
 */
class DemoDentistScheduleSeeder extends Seeder
{
    private const FROM = '2026-01-01';

    /** [ISO weekdays, start, end, slot minutes, room code, status] */
    private const PERIODS = [
        [[6, 7, 1, 2, 3, 4], '08:00', '12:00', 30, 'ROOM-01', 'active'],
        [[6, 7, 1, 2, 3], '13:00', '16:00', 30, 'ROOM-02', 'active'],
        [[4], '09:00', '11:00', 30, null, 'inactive'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo dentist schedules may only be seeded in local or testing environments.');
        }

        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('clinic_branches.is_main_branch', 1)->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id']);
            $hasRooms = Schema::hasTable('clinic_rooms');

            foreach ($branches as $branch) {
                $dentist = DB::table('dentists')
                    ->where('clinic_id', $branch->clinic_id)
                    ->where('professional_registration_no', 'DEMO-DENT-'.$branch->clinic_id)
                    ->where('professional_status', 'active')
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('dentist_branch_assignments as a')
                        ->whereColumn('a.dentist_id', 'dentists.id')->where('a.branch_id', $branch->branch_id)
                        ->where('a.status', 'active')->where('a.starts_on', '<=', self::FROM)->whereNull('a.ends_on'))
                    ->value('id');
                if ($dentist === null) {
                    continue;
                }

                foreach (self::PERIODS as [$days, $start, $end, $slot, $roomCode, $status]) {
                    $roomId = $hasRooms && $roomCode !== null
                        ? DB::table('clinic_rooms')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->branch_id,
                            'code' => $roomCode, 'is_active' => 1])->whereNull('deleted_at')->value('id')
                        : null;

                    foreach ($days as $weekday) {
                        if (! $this->insideBranchHours((int) $branch->branch_id, $weekday, $start, $end)
                            || DentistSchedule::withTrashed()->where([
                                'dentist_id' => $dentist, 'weekday' => $weekday, 'starts_at_local' => $start, 'effective_from' => self::FROM,
                            ])->exists()) {
                            continue;
                        }

                        $schedule = new DentistSchedule(['starts_at_local' => $start, 'ends_at_local' => $end,
                            'slot_minutes' => $slot, 'effective_from' => self::FROM, 'room_id' => $roomId]);
                        $schedule->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->branch_id,
                            'dentist_id' => $dentist, 'weekday' => $weekday, 'status' => $status]);
                        if (! $schedule->save()) {
                            throw new RuntimeException('Dentist schedule seed failed.');
                        }
                        $audit->record('dentist_schedule.created', 'dentist_schedule', $schedule->getKey(),
                            source: 'console', clinicId: (int) $branch->clinic_id, scope: 'clinic');
                    }
                }
            }
        });
    }

    /** No hours configured for the weekday means no restriction; otherwise the period must fit one shift. */
    private function insideBranchHours(int $branchId, int $isoWeekday, string $start, string $end): bool
    {
        $shifts = DB::table('branch_working_hours')->where('branch_id', $branchId)->where('weekday', $isoWeekday - 1);
        if (! (clone $shifts)->exists()) {
            return true;
        }

        return (clone $shifts)->where('opens_at', '<=', $start)->where('closes_at', '>=', $end)->exists();
    }
}
