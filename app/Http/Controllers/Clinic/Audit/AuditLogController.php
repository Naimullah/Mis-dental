<?php

namespace App\Http\Controllers\Clinic\Audit;

use App\Http\Controllers\Controller;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditLogTimeline;
use App\Services\Clinics\ClinicManagementAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Read only: what this clinic's accounts did, in the branches the reader may see. */
class AuditLogController extends Controller
{
    public function index(
        Request $request,
        Clinic $clinic,
        AuditLogTimeline $timeline,
        ClinicManagementAccess $clinics,
        BranchMembershipAccess $access,
    ): Response {
        $actor = $request->user();
        $clinics->authorize($actor, $clinic, Permission::VIEW_CLINIC_AUDIT_LOGS);

        $branches = ClinicBranch::query()->where('clinic_id', $clinic->id)->orderBy('code')->get()
            ->filter(fn (ClinicBranch $branch): bool => in_array(
                Permission::VIEW_CLINIC_AUDIT_LOGS,
                $access->permissions($actor, $branch),
                true,
            ));
        $ids = $branches->modelKeys();

        $filters = $timeline->filters($request);
        // The clinic comes from the address alone.
        unset($filters['clinic_id']);
        abort_if(isset($filters['branch_id']) && ! in_array((int) $filters['branch_id'], $ids, true), 403);

        $visible = AuditLog::query()
            ->where('scope', 'clinic')
            ->where('clinic_id', $clinic->id)
            ->where(fn (Builder $branch) => $branch->whereNull('branch_id')->orWhereIn('branch_id', $ids));

        Inertia::encryptHistory();

        return Inertia::render('clinic/audit-logs/index', [
            ...$timeline->page($visible, $filters),
            'clinic' => $clinic->only(['id', 'code', 'name']),
            'branches' => $branches->map->only(['id', 'code', 'name'])->values(),
        ]);
    }
}
