<?php

namespace App\Policies\Patients;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Patients\PatientPortalIdentity;
use Illuminate\Support\Facades\DB;

final class PatientConsentPolicy
{
    public function __construct(private readonly ?PatientPortalIdentity $identity = null) {}

    public function viewAny(User $actor, int $clinic, int $patient): bool
    {
        return $this->allowed($actor, $clinic, $patient);
    }

    public function create(User $actor, int $clinic, int $patient): bool
    {
        return $this->allowed($actor, $clinic, $patient, Permission::CREATE_PATIENT_CONSENTS);
    }

    public function update(User $actor, int $clinic, int $patient): bool
    {
        return $this->allowed($actor, $clinic, $patient, Permission::UPDATE_PATIENT_CONSENTS);
    }

    public function voidConsent(User $actor, int $clinic, int $patient): bool
    {
        return $this->allowed($actor, $clinic, $patient, Permission::VOID_PATIENT_CONSENTS);
    }

    public function signAs(User $actor, int $clinic, int $patient, string $relationship, bool $guardian): bool
    {
        return $this->identity !== null && $this->identity->canSignAs($actor, $clinic, $patient, $relationship, $guardian);
    }

    private function allowed(User $actor, int $clinic, int $patient, ?string $action = null): bool
    {
        if (! $this->identity || ! $actor->is_active || ! User::whereKey($actor->id)->where('is_active', true)->exists()) {
            return false;
        }
        $required = array_filter([Permission::VIEW_PATIENT_CONSENTS, $action]);
        $grants = $this->identity->permissions($actor, $clinic, $patient);
        if (array_diff($required, $grants) || Permission::whereIn('code', $required)->whereNull('deleted_at')->count() !== count($required)) {
            return false;
        }

        return DB::table('patients')->join('clinics', 'clinics.id', '=', 'patients.clinic_id')
            ->join('clinic_settings', 'clinic_settings.clinic_id', '=', 'clinics.id')
            ->where('clinics.id', $clinic)->where('clinics.status', 'active')
            ->where('clinic_settings.patient_portal_enabled', true)->where('patients.id', $patient)
            ->when($action !== null, fn ($query) => $query->where('patients.status', 'active'))->exists();
    }
}
