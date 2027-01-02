<?php

namespace App\Policies\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Patients\VerifiedPatientPortalIdentity;
use Illuminate\Support\Facades\DB;

final class PatientReviewPolicy
{
    public function __construct(private VerifiedPatientPortalIdentity $portal, private BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function authorize(User $actor, int $clinic, int $branch, ?int $patient, string $action): array
    {
        $site = ClinicBranch::where('clinic_id', $clinic)->where('status', 'active')->find($branch);
        abort_unless($site && $actor->is_active && DB::table('clinics')->where('id', $clinic)->where('status', 'active')->exists(), 403);
        if ($patient === null) {
            abort_unless($actor->scope === 'clinic' && in_array(P::MODERATE_PATIENT_REVIEWS, $this->access->permissions($actor, $site), true)
                && in_array($action, ['view', 'publish', 'reject', 'unpublish'], true), 403);

            return ['view' => true, 'moderate' => true];
        }
        abort_unless(DB::table('clinic_settings')->where('clinic_id', $clinic)->where('patient_portal_enabled', true)->exists()
            && DB::table('patients')->where('clinic_id', $clinic)->where('id', $patient)->where('status', 'active')->exists()
            && User::whereKey($actor->id)->where('is_active', true)->whereNotNull('email_verified_at')->exists(), 403);
        $grants = $this->portal->reviewGrants($actor, $clinic, $patient, $branch);
        $codes = P::whereIn('code', $grants)->whereNull('deleted_at')->pluck('code');
        $held = in_array($clinic, config('patient-reviews.retention_holds', []), true);
        $abilities = [
            'view' => $codes->contains(P::VIEW_PATIENT_REVIEWS),
            'create' => $codes->contains(P::CREATE_PATIENT_REVIEWS),
            'update' => $codes->contains(P::UPDATE_PATIENT_REVIEWS),
            'delete' => ! $held && $codes->contains(P::DELETE_PATIENT_REVIEWS),
            'restore' => ! $held && $codes->contains(P::RESTORE_PATIENT_REVIEWS),
        ];
        abort_unless($abilities['view'] && ($abilities[$action] ?? false), 403);

        return $abilities;
    }
}
