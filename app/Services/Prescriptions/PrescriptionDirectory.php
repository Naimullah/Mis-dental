<?php

namespace App\Services\Prescriptions;

use App\Models\Branches\ClinicBranch;
use App\Policies\PatientBranchAccessPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PrescriptionDirectory
{
    public function __construct(private readonly PatientBranchAccessPolicy $patients) {}

    public function patients(ClinicBranch $branch): Builder
    {
        return $this->patients->clinicalPatients($branch)->select('patients.id', 'patients.patient_no', 'patients.status')->toBase();
    }

    public function dentists(ClinicBranch $branch, string $utc): Builder
    {
        $date = CarbonImmutable::parse($utc, 'UTC')->setTimezone($branch->getAttribute('time_zone') ?: 'UTC')->toDateString();

        return DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->join('dentist_branch_assignments as a', 'a.dentist_id', '=', 'd.id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'a.clinic_id' => $branch->clinic_id, 'e.clinic_id' => $branch->clinic_id,
                'a.branch_id' => $branch->id, 'a.status' => 'active', 'd.professional_status' => 'active', 'e.status' => 'active'])
            ->where('a.starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $date));
    }

    public function sources(ClinicBranch $branch, int $patient, int $dentist, string $kind): Builder
    {
        $query = DB::table($kind === 'examination' ? 'examinations' : 'treatment_sessions')
            ->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'patient_id' => $patient, 'dentist_id' => $dentist]);

        return $kind === 'session' ? $query->where('status', '<>', 'cancelled') : $query;
    }
}
