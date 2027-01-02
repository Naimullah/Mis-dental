<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class NotificationDeliveryPolicy
{
    public function __construct(private BranchMembershipAccess $access) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $held = $actor->scope === 'clinic' && $actor->is_active ? $this->access->permissions($actor, $branch) : [];
        $view = ! array_diff([P::VIEW_PATIENTS, P::VIEW_NOTIFICATION_DELIVERIES], $held);
        $update = $view && in_array(P::UPDATE_NOTIFICATION_DELIVERIES, $held, true);
        $resolve = $view && $branch->status === BranchStatus::Active
            && ! array_diff([P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_APPOINTMENTS], $held);
        $simulate = $update && app()->environment(['local', 'testing']) && config('notification-deliveries.simulate') === true;

        return [
            'view' => $view,
            'queue' => $resolve && in_array(P::CREATE_NOTIFICATION_DELIVERIES, $held, true),
            'cancel' => $update,
            'accept' => $simulate && $resolve,
            'confirm' => $simulate,
            'fail' => $simulate,
        ];
    }
}
