<?php

namespace App\Http\Middleware;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one gate for clinic-facing routes: `branch.permission:<code>` on a route with a {branch}
 * parameter. It requires an effective membership of that branch whose roles grant the permission.
 * Platform permissions are never granted this way.
 */
class EnsureBranchPermission
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $branch = $request->route('branch');
        if (! $branch instanceof ClinicBranch) {
            $branch = ClinicBranch::query()->findOrFail($branch);
        }
        $clinic = $request->route('clinic');
        if ($clinic !== null) {
            $clinicId = $clinic instanceof Clinic ? $clinic->getKey() : $clinic;
            abort_unless((string) $branch->clinic_id === (string) $clinicId, 404);
        }

        $user = $request->user();
        abort_unless($user instanceof User && in_array($permission, $this->access->permissions($user, $branch), true), 403);

        return $next($request);
    }
}
