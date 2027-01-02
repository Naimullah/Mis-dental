<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PatientDocumentPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return array<string, bool> */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $permissions = $this->access->permissions($actor, $branch);
        $view = ! array_diff([P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_CLINICAL_PATIENT_DOCUMENTS], $permissions);
        $allows = static fn (string $code): bool => $view && in_array($code, $permissions, true);
        $create = $allows(P::CREATE_CLINICAL_PATIENT_DOCUMENTS);
        $update = $allows(P::UPDATE_CLINICAL_PATIENT_DOCUMENTS);
        $download = $allows(P::DOWNLOAD_CLINICAL_PATIENT_DOCUMENTS);
        $teeth = $allows(P::VIEW_PATIENT_DOCUMENT_TEETH);

        return [
            'view' => $view, 'upload' => $create, 'mark-error' => $update, 'supersede' => $create && $update,
            'download' => $download, 'history' => $download && $allows(P::DOWNLOAD_HISTORICAL_CLINICAL_PATIENT_DOCUMENTS),
            'teeth_view' => $teeth, 'teeth_create' => $teeth && $create && $allows(P::CREATE_PATIENT_DOCUMENT_TEETH),
            'teeth' => $teeth && $update && $allows(P::UPDATE_PATIENT_DOCUMENT_TEETH),
            'examination_id' => $allows(P::VIEW_EXAMINATIONS), 'session_id' => $allows(P::VIEW_TREATMENT_SESSIONS),
        ];
    }
}
