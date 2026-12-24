<?php

namespace Database\Seeders\Examinations;

use App\Models\Examinations\Examination;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: three fictional examinations (one amended, one signed, one draft) at the main branch of each demo
 * clinic, for the demo dentist and the demo patients PT-000001 to PT-000003, linked to the demo appointments of the week
 * of Saturday 19 December 2026 when they exist. All text is plainly synthetic ("Demo ..."). Local/testing only;
 * idempotent by clinic, patient and examination time including every state; a signed console audit per insert without
 * any clinical text; every signed text also gets its retained note version; the whole batch rolls back if audit
 * storage fails. The demo user stands in for the dentist as signer: the service (not this seeder) enforces that only the
 * examining dentist signs. Run with: php artisan db:seed --class="Database\Seeders\Examinations\DemoExaminationSeeder"
 */
class DemoExaminationSeeder extends Seeder
{
    /** [patient no, local examination time, appointment local start, path of states] */
    private const EXAMINATIONS = [
        ['PT-000001', '2026-12-19 08:00', '2026-12-19 08:00', ['signed', 'amended']],
        ['PT-000002', '2026-12-19 08:30', '2026-12-19 08:30', ['signed']],
        ['PT-000003', '2026-12-19 09:30', '2026-12-19 09:30', []],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo examinations may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('examinations') || ! Schema::hasTable('appointments')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo examinations were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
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
                $patients = DB::table('patients')->where('clinic_id', $clinicId)->where('status', 'active')
                    ->where('registered_at_branch_id', $branch->branch_id)->pluck('id', 'patient_no');
                if ($dentist === null || $patients->count() < 3) {
                    continue;
                }
                $zone = $branch->time_zone ?: 'UTC';

                foreach (self::EXAMINATIONS as $index => [$patientNo, $when, $appointmentStart, $path]) {
                    $examinedAt = Carbon::parse($when, $zone)->utc()->format('Y-m-d H:i:s');
                    if (! $patients->has($patientNo) || Examination::where(['clinic_id' => $clinicId, 'patient_id' => $patients[$patientNo], 'examined_at' => $examinedAt])->exists()) {
                        continue;
                    }
                    $appointment = DB::table('appointments')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id,
                        'patient_id' => $patients[$patientNo], 'dentist_id' => $dentist,
                        'starts_at' => Carbon::parse($appointmentStart, $zone)->utc()->format('Y-m-d H:i:s')])->value('id');
                    $taken = $appointment !== null && Examination::where(['clinic_id' => $clinicId, 'appointment_id' => $appointment])->exists();

                    $examination = new Examination([
                        'dentist_id' => $dentist, 'appointment_id' => $taken ? null : $appointment,
                        'chief_complaint' => 'Demo complaint '.($index + 1), 'clinical_notes' => 'Demo clinical note '.($index + 1).' (fictional).',
                        'examined_at' => $examinedAt,
                    ]);
                    $examination->forceFill(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patients[$patientNo],
                        'status' => 'draft', 'created_by' => $actor]);
                    if (! $examination->save()) {
                        throw new RuntimeException('Examination seed failed.');
                    }
                    $audit->record('examination.created', 'examination', $examination->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');

                    foreach ($path as $number => $state) {
                        $now = now()->format('Y-m-d H:i:s');
                        if ($state === 'signed') {
                            $examination->forceFill(['status' => 'signed', 'signed_at' => $now, 'signed_by' => $actor]);
                        } else {
                            $examination->forceFill(['status' => 'amended', 'clinical_notes' => $examination->clinical_notes.' Amended (fictional).']);
                        }
                        if (! $examination->save()) {
                            throw new RuntimeException('Examination seed failed.');
                        }
                        DB::table('examination_note_versions')->insert([
                            'clinic_id' => $clinicId, 'examination_id' => $examination->getKey(), 'version_no' => $number + 1, 'status' => $state,
                            'dentist_id' => $dentist, 'chief_complaint' => $examination->chief_complaint, 'clinical_notes' => $examination->clinical_notes,
                            'examined_at' => $examinedAt, 'authored_locale_code' => null, 'saved_by' => $actor, 'saved_at' => $now,
                        ]);
                        $audit->record('examination.'.$state, 'examination', $examination->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');
                    }
                }
            }
        });
    }
}
