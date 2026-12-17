<?php

namespace App\Services\AppointmentEvents;

use App\Models\Appointments\AppointmentEvent;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read access to the status history of one branch's appointments. Events are written only by the appointment service,
 * in the same transaction as the change; nothing here creates, edits or deletes. Needs an active membership of that
 * exact branch granting both the appointment-event view and the appointment view permissions. The note needs the
 * appointment reason permission.
 */
final class AppointmentEventService
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @return Builder<AppointmentEvent> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        abort_if(array_diff([Permission::VIEW_APPOINTMENT_EVENTS, Permission::VIEW_APPOINTMENTS], $this->access->permissions($actor, $branch)) !== [], 403);

        return AppointmentEvent::forBranch((int) $branch->clinic_id, (int) $branch->getKey());
    }

    /** @return list<string> */
    public function granted(User $actor, ClinicBranch $branch): array
    {
        return $this->access->permissions($actor, $branch);
    }

    /**
     * The people who recorded events at this branch, for the actor filter.
     *
     * @return list<array{id: int, name: string}>
     */
    public function actors(User $actor, ClinicBranch $branch): array
    {
        $this->visible($actor, $branch);
        $ids = DB::table('appointment_events')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->getKey())->distinct()->pluck('actor_user_id');
        $actors = [];
        foreach (DB::table('users')->whereIn('id', $ids)->orderBy('name')->orderBy('id')->limit(100)->get(['id', 'name']) as $row) {
            $actors[] = ['id' => (int) $row->id, 'name' => (string) $row->name];
        }

        return $actors;
    }
}
