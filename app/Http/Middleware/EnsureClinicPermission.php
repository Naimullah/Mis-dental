<?php

namespace App\Http\Middleware;

use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\ClinicManagementAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class EnsureClinicPermission
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->scope === 'clinic' && $actor->is_active, 403);

        $clinic = $request->route('clinic');
        if (! $clinic instanceof Clinic) {
            $clinic = Clinic::query()->findOrFail((int) $clinic);
        }
        abort_unless($clinic->status === ClinicStatus::Active, 403);

        $allowed = ClinicBranch::query()
            ->where('clinic_id', $clinic->id)
            ->get()
            ->contains(fn (ClinicBranch $branch): bool => in_array(
                $permission,
                $this->access->permissions($actor, $branch),
                true,
            ));

        abort_unless($allowed, 403);
        if (ClinicManagementAccess::requiresAdministrator($permission)) {
            $isSuperAdmin = DB::table('user_branch_roles')
                ->join('user_branch_memberships', 'user_branch_memberships.id', '=', 'user_branch_roles.membership_id')
                ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
                ->where('user_branch_memberships.user_id', $actor->id)
                ->where('user_branch_memberships.clinic_id', $clinic->id)
                ->where('user_branch_memberships.status', 'active')
                ->where('roles.code', 'clinic_admin')
                ->exists();
            abort_unless($isSuperAdmin, 403);
        }

        return $next($request);
    }
}
