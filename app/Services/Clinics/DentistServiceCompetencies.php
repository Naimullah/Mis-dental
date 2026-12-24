<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Table 111: which clinic services a dentist performs. Unticking switches is_active off; ticking again is a new,
 * audited authorization of the same row. It records competence only: nothing else is filtered by it.
 */
class DentistServiceCompetencies
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Active service ids of the given dentists in one clinic.
     *
     * @param  list<int>  $dentistIds
     * @return array<int, list<int>>
     */
    public function current(Clinic $clinic, array $dentistIds): array
    {
        $map = [];
        $rows = DB::table('dentist_service_competencies')->where('clinic_id', $clinic->id)
            ->whereIn('dentist_id', $dentistIds)->where('is_active', true)
            ->orderBy('clinic_service_id')->get(['dentist_id', 'clinic_service_id']);
        foreach ($rows as $row) {
            $row = (array) $row;
            $map[(int) $row['dentist_id']][] = (int) $row['clinic_service_id'];
        }

        return $map;
    }

    /**
     * Replaces the dentist's active competencies with the given services.
     *
     * @param  list<int>  $serviceIds
     */
    public function sync(User $actor, Clinic $clinic, int $dentistId, array $serviceIds): void
    {
        DB::transaction(function () use ($actor, $clinic, $dentistId, $serviceIds): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $dentist = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->where('d.clinic_id', $clinic->id)->where('d.id', $dentistId)->lockForUpdate()->first(['e.status']);
            abort_if($dentist === null, 404);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['service_ids' => __('A closed clinic cannot be changed.')]);
            }

            $rows = DB::table('dentist_service_competencies')->where('clinic_id', $clinic->id)
                ->where('dentist_id', $dentistId)->lockForUpdate()->get(['clinic_service_id', 'is_active']);
            $active = $rows->where('is_active', true)->pluck('clinic_service_id')->map(fn ($id): int => (int) $id)->all();
            $known = $rows->pluck('clinic_service_id')->map(fn ($id): int => (int) $id)->all();
            $add = array_values(array_diff($serviceIds, $active));
            $remove = array_values(array_diff($active, $serviceIds));

            if ($add !== []) {
                Gate::forUser($actor)->authorize(Permission::CREATE_DENTIST_SERVICE_COMPETENCIES);
            }
            if ($remove !== []) {
                Gate::forUser($actor)->authorize(Permission::UPDATE_DENTIST_SERVICE_COMPETENCIES);
            }

            if ($add !== []) {
                if (((array) $dentist)['status'] === 'terminated') {
                    throw ValidationException::withMessages(['service_ids' => __('A terminated employee record cannot be changed.')]);
                }
                // Only this clinic's active services; another clinic's service is never linked.
                $allowed = DB::table('clinic_services')->where('clinic_id', $clinic->id)->whereIn('id', $add)
                    ->where('is_active', true)->lockForUpdate()->count();
                if ($allowed !== count($add)) {
                    throw ValidationException::withMessages(['service_ids' => __('Choose active services of this clinic.')]);
                }
            }

            foreach ($add as $id) {
                $key = ['dentist_id' => $dentistId, 'clinic_service_id' => $id];
                if (in_array($id, $known, true)) {
                    DB::table('dentist_service_competencies')->where('clinic_id', $clinic->id)->where($key)->update(['is_active' => true]);
                } else {
                    DB::table('dentist_service_competencies')->insert([...$key, 'clinic_id' => $clinic->id, 'is_active' => true]);
                }
                $this->record('added', $actor, $clinic, $dentistId, $id);
            }
            foreach ($remove as $id) {
                DB::table('dentist_service_competencies')->where('clinic_id', $clinic->id)
                    ->where(['dentist_id' => $dentistId, 'clinic_service_id' => $id])->update(['is_active' => false]);
                $this->record('removed', $actor, $clinic, $dentistId, $id);
            }
        });
    }

    private function record(string $event, User $actor, Clinic $clinic, int $dentistId, int $serviceId): void
    {
        $this->audit->record('clinic.dentist_competency_'.$event, 'dentist_service_competency', $dentistId.':'.$serviceId, $actor, clinicId: $clinic->id);
    }
}
