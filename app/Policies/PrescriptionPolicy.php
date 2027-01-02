<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Prescriptions\PrescriptionDirectory;

final class PrescriptionPolicy
{
    private const ACTIONS = [
        'view' => P::VIEW_PRESCRIPTIONS, 'detail' => P::VIEW_SENSITIVE_PATIENT_DATA,
        'create' => P::CREATE_PRESCRIPTIONS, 'update' => P::UPDATE_PRESCRIPTIONS,
        'sign' => P::SIGN_PRESCRIPTIONS, 'print' => P::PRINT_PRESCRIPTIONS,
        'cancel-draft' => P::CANCEL_PRESCRIPTIONS, 'cancel-signed' => P::CANCEL_PRESCRIPTIONS,
    ];

    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PrescriptionDirectory $directory,
    ) {}

    /** @return array<string, bool> */
    public function abilities(User $user, ClinicBranch $branch): array
    {
        $grants = $this->access->permissions($user, $branch);
        $view = ! array_diff([P::VIEW_PATIENTS, P::VIEW_PRESCRIPTIONS], $grants);
        $sensitive = $view && in_array(P::VIEW_SENSITIVE_PATIENT_DATA, $grants, true);
        $can = [];
        foreach (self::ACTIONS as $action => $code) {
            $can[$action] = ($action === 'view' ? $view : $sensitive) && in_array($code, $grants, true);
        }
        $can['items'] = $sensitive && in_array(P::VIEW_PRESCRIPTION_ITEMS, $grants, true);
        $can['medicines'] = $can['items'] && in_array(P::VIEW_BRANCH_MEDICINES, $grants, true);
        $can['examination'] = $sensitive && in_array(P::VIEW_EXAMINATIONS, $grants, true);
        $can['session'] = $sensitive && in_array(P::VIEW_TREATMENT_SESSIONS, $grants, true);
        $can['safety'] = $sensitive && ! array_diff([P::VIEW_PATIENT_ALLERGIES, P::VIEW_PATIENT_MEDICATIONS], $grants);
        $can['reviews'] = $can['safety'] && $can['items'] && in_array(P::VIEW_PRESCRIPTION_SAFETY_REVIEWS, $grants, true);
        $can['sign'] = $can['sign'] && $can['reviews'];
        $can['print'] = $can['print'] && $can['items'];

        return $can;
    }

    /** @return array<string, bool> */
    public function authorize(User $user, ClinicBranch $branch, string $action): array
    {
        $can = $this->abilities($user, $branch);
        abort_unless(isset(self::ACTIONS[$action]) && $can[$action], 403);

        return $can;
    }

    public function isPrescriber(User $user, ClinicBranch $branch, int $dentist): bool
    {
        return $this->directory->dentists($branch, now()->utc()->toDateTimeString())
            ->where('d.id', $dentist)->where('e.user_id', $user->id)->exists();
    }
}
