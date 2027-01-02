<?php

namespace App\Services\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Policies\PatientAddressPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientDuplicateReviewPolicy;
use App\Policies\PatientIdentityDocumentPolicy;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

final class PatientRegistry
{
    public function __construct(
        private PatientBranchAccessPolicy $patients,
        private BranchMembershipAccess $access,
        private PatientDuplicateReviewService $reviews,
        private PatientDuplicateReviewPolicy $reviewPolicy,
        private PatientAddressService $addresses,
        private PatientAddressPolicy $addressPolicy,
        private PatientIdentityDocumentService $documents,
        private PatientIdentityDocumentPolicy $documentPolicy,
    ) {}

    private function abilities(array $permissions): array
    {
        $has = fn (...$grants) => ! array_diff([P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, ...$grants], $permissions);

        $review = $this->reviewPolicy->abilities($permissions);
        $address = $this->addressPolicy->abilities($permissions);
        $document = $this->documentPolicy->abilities($permissions);

        return [
            'addresses' => $address['view'],
            'address' => $address['manage'],
            'documents' => $document['view'],
            'document' => $document['create'],
            'updateDocument' => $document['update'],
            'review' => $review['view'],
            'openReview' => $review['create'],
            'decideReview' => $review['update'],
            'verify' => $has(P::VERIFY_PATIENT_CONTACT, P::UPDATE_PATIENTS),
        ];
    }

    private function visible(ClinicBranch $branch)
    {
        return $this->patients->clinicalPatients($branch)->where('patients.clinic_id', $branch->clinic_id);
    }

    public function profile(ClinicBranch $branch, int $patient, User $actor): array
    {
        $can = $this->abilities($this->access->permissions($actor, $branch));
        if (! in_array(true, $can, true)) {
            return ['can' => $can];
        }
        $this->visible($branch)->findOrFail($patient, ['patients.id']);
        $result = ['can' => $can];
        if ($can['addresses']) {
            $result['addresses'] = $this->addresses->history($branch, $patient);
            if ($can['address']) {
                $result['areas'] = DB::table('administrative_areas')->where('is_active', true)->orderBy('country_code')->orderBy('canonical_name')->get(['id', 'country_code', 'canonical_name as name']);
            }
        }
        if ($can['documents']) {
            $result += $this->documents->profile($actor, $branch, $patient);
        }
        if ($can['review']) {
            $result['reviews'] = $this->reviews->summaries($actor, $branch, $patient);
        }

        return $result;
    }
}
