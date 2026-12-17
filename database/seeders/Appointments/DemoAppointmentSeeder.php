<?php

namespace Database\Seeders\Appointments;

use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentEvent;
use App\Services\Appointments\AppointmentNumberAllocator;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: eight fictional appointments, one per state, for the demo dentist at the main branch of each demo
 * clinic, on fixed dates in the week of Saturday 19 December 2026 so reruns never duplicate. Uses the demo patients
 * PT-000001 to PT-000003, the demo rooms and the demo schedules; creates two fictional clinic services when the clinic
 * has none. Local/testing only; idempotent by clinic, dentist and start time including archived rows; numbers come
 * from the clinic sequence; a signed console audit per insert without free text; the whole batch rolls back if audit
 * storage fails. Every row is created in a lawful first state and then moved along the allowed path; when the
 * appointment_events table exists, each booking and move also gets its event, with a signed audit event.
 * Run with: php artisan db:seed --class="Database\Seeders\Appointments\DemoAppointmentSeeder"
 */
class DemoAppointmentSeeder extends Seeder
{
    private const SERVICES = [
        'DEMO-CHECKUP' => ['Demo check-up', 30],
        'DEMO-CLEANING' => ['Demo cleaning', 60],
    ];

    /** [date, local start, minutes, patient no, service code, source, path of states, room code] */
    private const APPOINTMENTS = [
        ['2026-12-19', '08:00', 30, 'PT-000001', 'DEMO-CHECKUP', 'staff', ['confirmed', 'arrived', 'in_treatment', 'completed'], 'ROOM-01'],
        ['2026-12-19', '08:30', 60, 'PT-000002', 'DEMO-CLEANING', 'staff', ['confirmed', 'arrived', 'in_treatment'], 'ROOM-01'],
        ['2026-12-19', '09:30', 30, 'PT-000003', 'DEMO-CHECKUP', 'walk_in', ['arrived'], 'ROOM-01'],
        ['2026-12-20', '08:00', 30, 'PT-000001', 'DEMO-CHECKUP', 'staff', ['confirmed'], 'ROOM-01'],
        ['2026-12-20', '09:00', 30, 'PT-000002', 'DEMO-CHECKUP', 'staff', ['pending'], 'ROOM-01'],
        ['2026-12-20', '10:00', 30, 'PT-000003', 'DEMO-CHECKUP', 'staff', ['pending', 'cancelled'], 'ROOM-01'],
        ['2026-12-20', '11:00', 30, 'PT-000001', 'DEMO-CHECKUP', 'staff', ['confirmed', 'no_show'], 'ROOM-01'],
        ['2026-12-20', '11:30', 30, 'PT-000002', 'DEMO-CHECKUP', 'staff', ['pending', 'expired'], 'ROOM-01'],
    ];

    public function run(AuditTrail $audit, AppointmentNumberAllocator $numbers): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo appointments may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('dentist_schedules') || ! Schema::hasTable('clinic_rooms')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo appointments were skipped.');

            return;
        }

        $events = Schema::hasTable('appointment_events');
        $record = function (Appointment $appointment, ?string $from, string $to) use ($audit, $actor): void {
            $event = new AppointmentEvent;
            $event->forceFill(['clinic_id' => $appointment->clinic_id, 'branch_id' => $appointment->branch_id, 'appointment_id' => $appointment->getKey(),
                'previous_status' => $from, 'new_status' => $to, 'actor_user_id' => $actor, 'occurred_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
            if (! $event->save()) {
                throw new RuntimeException('Appointment event seed failed.');
            }
            $audit->record('appointment_event.created', 'appointment_event', $event->getKey(),
                source: 'console', clinicId: (int) $appointment->clinic_id, scope: 'clinic');
        };

        DB::transaction(function () use ($audit, $numbers, $actor, $events, $record): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('clinic_branches.is_main_branch', 1)->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')
                ->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id', 'clinic_branches.time_zone']);

            foreach ($branches as $branch) {
                $clinicId = (int) $branch->clinic_id;
                $dentist = DB::table('dentists')->where('clinic_id', $clinicId)
                    ->where('professional_registration_no', 'DEMO-DENT-'.$clinicId)->where('professional_status', 'active')->value('id');
                $scheduled = $dentist !== null && DB::table('dentist_schedules')->where(['clinic_id' => $clinicId,
                    'branch_id' => $branch->branch_id, 'dentist_id' => $dentist, 'status' => 'active'])->whereNull('deleted_at')->exists();
                $patients = DB::table('patients')->where('clinic_id', $clinicId)->where('status', 'active')
                    ->where('registered_at_branch_id', $branch->branch_id)->pluck('id', 'patient_no');
                if (! $scheduled || $patients->count() < 3) {
                    continue;
                }

                $services = $this->services($clinicId);
                $zone = $branch->time_zone ?: 'UTC';

                foreach (self::APPOINTMENTS as [$date, $time, $minutes, $patientNo, $serviceCode, $source, $path, $roomCode]) {
                    $start = Carbon::parse("$date $time", $zone)->utc();
                    $stored = $start->format('Y-m-d H:i:s');
                    if (! $patients->has($patientNo) || Appointment::withTrashed()->where(['clinic_id' => $clinicId,
                        'dentist_id' => $dentist, 'starts_at' => $stored])->exists()) {
                        continue;
                    }
                    $roomId = DB::table('clinic_rooms')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id,
                        'code' => $roomCode, 'is_active' => 1])->whereNull('deleted_at')->value('id');

                    $appointment = new Appointment(['dentist_id' => $dentist, 'room_id' => $roomId,
                        'clinic_service_id' => $services[$serviceCode], 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($minutes)]);
                    $first = $path[0];
                    $appointment->forceFill([
                        'clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patients[$patientNo],
                        'appointment_no' => $numbers->allocate($clinicId), 'status' => $first, 'source' => $source,
                        'pending_expires_at' => $first === 'pending' ? $start->copy()->subDay()->format('Y-m-d H:i:s') : null,
                        'created_by' => $actor,
                    ]);
                    if (! $appointment->save()) {
                        throw new RuntimeException('Appointment seed failed.');
                    }
                    $previous = null;
                    foreach ($path as $index => $state) {
                        if ($index > 0) {
                            $appointment->forceFill(['status' => $state, 'pending_expires_at' => null]);
                            if (! $appointment->save()) {
                                throw new RuntimeException('Appointment seed failed.');
                            }
                        }
                        if ($events) {
                            $record($appointment, $previous, $state);
                        }
                        $previous = $state;
                    }
                    $audit->record('appointment.created', 'appointment', $appointment->getKey(),
                        source: 'console', clinicId: $clinicId, scope: 'clinic');
                }
            }
        });
    }

    /** @return array<string, int> Clinic service ids by code, creating the two fictional ones when missing. */
    private function services(int $clinicId): array
    {
        $ids = [];
        foreach (self::SERVICES as $code => [$name, $minutes]) {
            $id = DB::table('clinic_services')->where('clinic_id', $clinicId)->whereRaw('lower(code) = ?', [strtolower($code)])->value('id');
            $ids[$code] = (int) ($id ?? DB::table('clinic_services')->insertGetId([
                'clinic_id' => $clinicId, 'code' => $code, 'display_name' => $name, 'default_duration_minutes' => $minutes, 'is_active' => 1,
            ]));
        }

        return $ids;
    }
}
