<?php

namespace Database\Seeders\Appointments;

use App\Enums\AppointmentHoldStatus;
use App\Models\Appointments\AppointmentHold;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Create and immediately release a fictional hold so the seed never occupies a live slot. */
class DemoAppointmentHoldSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo appointment holds are for local and testing environments only.');
        }

        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches as b')
                ->join('clinics as c', 'c.id', '=', 'b.clinic_id')
                ->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('b.is_main_branch', 1)->where('b.status', 'active')
                ->get(['b.id', 'b.clinic_id', 'b.time_zone']);

            foreach ($branches as $branch) {
                $clinic = (int) $branch->clinic_id;
                $branchId = (int) $branch->id;
                $start = Carbon::now($branch->time_zone ?: 'UTC')->next(Carbon::SATURDAY)->setTime(8, 0);
                $date = $start->toDateString();
                $schedule = DB::table('dentist_schedules as s')
                    ->join('dentists as d', 'd.id', '=', 's.dentist_id')
                    ->join('clinic_rooms as r', 'r.id', '=', 's.room_id')
                    ->where(['s.clinic_id' => $clinic, 's.branch_id' => $branchId, 's.weekday' => 6,
                        's.starts_at_local' => '08:00', 's.slot_minutes' => 30, 's.status' => 'active',
                        'd.professional_registration_no' => 'DEMO-DENT-'.$clinic, 'd.professional_status' => 'active',
                        'r.code' => 'ROOM-01', 'r.is_active' => 1])
                    ->whereNull('s.deleted_at')->whereNull('r.deleted_at')
                    ->where('s.effective_from', '<=', $date)
                    ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhere('s.effective_to', '>=', $date))
                    ->first(['s.dentist_id', 's.room_id']);
                $patient = DB::table('patients')->where(['clinic_id' => $clinic, 'registered_at_branch_id' => $branchId,
                    'patient_no' => 'PT-000001', 'status' => 'active'])->value('id');
                if (! $schedule || ! $patient || AppointmentHold::withTrashed()->forBranch($clinic, $branchId)->exists()) {
                    continue;
                }

                $start->utc();
                $end = $start->copy()->addMinutes(30);
                if (DB::table('appointments')->where('clinic_id', $clinic)
                    ->where(fn ($q) => $q->where('dentist_id', $schedule->dentist_id)->orWhere('room_id', $schedule->room_id))
                    ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists()) {
                    continue;
                }

                $hold = new AppointmentHold;
                $hold->forceFill([
                    'clinic_id' => $clinic, 'branch_id' => $branchId, 'dentist_id' => $schedule->dentist_id,
                    'patient_id' => $patient, 'room_id' => $schedule->room_id, 'starts_at' => $start, 'ends_at' => $end,
                    'expires_at' => now('UTC')->addMinutes(30), 'hold_token_hash' => hash('sha256', random_bytes(32)),
                ]);
                foreach ([AppointmentHoldStatus::Held, AppointmentHoldStatus::Released] as $status) {
                    $hold->status = $status;
                    if (! $hold->save()) {
                        throw new RuntimeException('Demo appointment hold could not be saved.');
                    }
                    $audit->record('appointment_hold.'.$status->value, 'appointment_hold', $hold->id,
                        source: 'console', clinicId: $clinic, scope: 'clinic');
                }
            }
        });
    }
}
