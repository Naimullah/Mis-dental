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
 * Table 110: which specialties a dentist has. A removal is logical (deleted_at); adding the same one again is a new,
 * audited authorization of the same row.
 */
class DentistSpecialties
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Current specialty ids of the given dentists of one clinic (or of every clinic when none is given).
     *
     * @param  list<int>  $dentistIds
     * @return array<int, list<int>>
     */
    public function current(?Clinic $clinic, array $dentistIds): array
    {
        $map = [];
        $rows = DB::table('dentist_specialties')->whereIn('dentist_id', $dentistIds)->whereNull('deleted_at')
            ->when($clinic !== null, fn ($query) => $query->where('clinic_id', $clinic->id))
            ->orderBy('specialty_id')->get(['dentist_id', 'specialty_id']);
        foreach ($rows as $row) {
            $row = (array) $row;
            $map[(int) $row['dentist_id']][] = (int) $row['specialty_id'];
        }

        return $map;
    }

    /**
     * Replaces the dentist's specialties with the given list.
     *
     * @param  list<int>  $specialtyIds
     */
    public function sync(User $actor, Clinic $clinic, int $dentistId, array $specialtyIds): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_DENTIST_SPECIALTIES);

        DB::transaction(function () use ($actor, $clinic, $dentistId, $specialtyIds): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $dentist = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->where('d.clinic_id', $clinic->id)->where('d.id', $dentistId)->lockForUpdate()->first(['e.status']);
            abort_if($dentist === null, 404);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['specialty_ids' => __('A closed clinic cannot be changed.')]);
            }

            $rows = DB::table('dentist_specialties')->where('dentist_id', $dentistId)->lockForUpdate()->get(['specialty_id', 'deleted_at']);
            $active = $rows->whereNull('deleted_at')->pluck('specialty_id')->map(fn ($id): int => (int) $id)->all();
            $known = $rows->pluck('specialty_id')->map(fn ($id): int => (int) $id)->all();
            $add = array_values(array_diff($specialtyIds, $active));
            $remove = array_values(array_diff($active, $specialtyIds));

            if ($add !== []) {
                if (((array) $dentist)['status'] === 'terminated') {
                    throw ValidationException::withMessages(['specialty_ids' => __('A terminated employee record cannot be changed.')]);
                }
                if (DB::table('specialties')->whereIn('id', $add)->where('is_active', true)->lockForUpdate()->count() !== count($add)) {
                    throw ValidationException::withMessages(['specialty_ids' => __('Choose active specialties.')]);
                }
            }

            foreach ($add as $id) {
                if (in_array($id, $known, true)) {
                    DB::table('dentist_specialties')->where(['dentist_id' => $dentistId, 'specialty_id' => $id])->update(['deleted_at' => null]);
                } else {
                    DB::table('dentist_specialties')->insert(['dentist_id' => $dentistId, 'specialty_id' => $id, 'clinic_id' => $clinic->id]);
                }
                $this->record('added', $actor, $clinic, $dentistId, $id);
            }
            foreach ($remove as $id) {
                DB::table('dentist_specialties')->where(['dentist_id' => $dentistId, 'specialty_id' => $id])->update(['deleted_at' => now()]);
                $this->record('removed', $actor, $clinic, $dentistId, $id);
            }
        });
    }

    private function record(string $event, User $actor, Clinic $clinic, int $dentistId, int $specialtyId): void
    {
        $this->audit->record('clinic.dentist_specialty_'.$event, 'dentist_specialty', $dentistId.':'.$specialtyId, $actor, clinicId: $clinic->id);
    }
}
