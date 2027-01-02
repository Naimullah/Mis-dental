<?php

namespace App\Http\Controllers\Clinic\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ClinicDashboardController extends Controller
{
    public function __construct(private BranchMembershipAccess $access) {}

    public function clinic(Request $request, Clinic $clinic): Response
    {
        return $this->render($request, $clinic, null);
    }

    public function branch(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        abort_unless($branch->clinic_id === $clinic->id, 404);

        return $this->render($request, $clinic, $branch);
    }

    private function render(Request $request, Clinic $clinic, ?ClinicBranch $selected): Response
    {
        $branches = ClinicBranch::where('clinic_id', $clinic->id)
            ->when($selected, fn ($query) => $query->whereKey($selected->id))
            ->whereIn('id', DB::table('user_branch_memberships')->select('branch_id')
                ->where('clinic_id', $clinic->id)->where('user_id', $request->user()->id))
            ->orderByDesc('is_main_branch')->orderBy('name')->get();
        $overview = [];
        $now = now('UTC')->toImmutable();
        foreach ($branches as $branch) {
            $grants = $this->access->permissions($request->user(), $branch);
            if (! in_array($selected ? Permission::VIEW_CLINIC_BRANCH_DASHBOARD : Permission::VIEW_CLINIC_DASHBOARD, $grants, true)) {
                continue;
            }

            $zone = $branch->time_zone ?: 'UTC';
            $day = $now->setTimezone($zone)->startOfDay();
            $scope = ['clinic_id' => $clinic->id, 'branch_id' => $branch->id];
            $row = ['name' => $branch->name, 'date' => $day->toDateString(), 'zone' => $zone, 'id' => $branch->id];
            if (in_array(Permission::VIEW_APPOINTMENTS, $grants, true)) {
                $visits = DB::table('appointments')->where($scope)->whereNull('deleted_at');
                $row['today'] = (clone $visits)->where('starts_at', '>=', $day->utc())
                    ->where('starts_at', '<', $day->addDay()->utc())->whereNotIn('status', ['cancelled', 'expired'])->count();
                $row['overdue'] = $visits->where('ends_at', '<=', $now)
                    ->whereIn('status', ['pending', 'confirmed', 'arrived', 'in_treatment'])->count();
                $row['appointments'] = route('clinic.appointments.index', [$clinic, $branch], false);
            }
            if (in_array(Permission::VIEW_APPOINTMENT_HOLDS, $grants, true)) {
                $row['holds'] = DB::table('appointment_holds')->where($scope)->whereNull('deleted_at')
                    ->where('status', 'held')->where('expires_at', '>', $now)->count();
                $row['holdUrl'] = route('clinic.appointment_holds.index', [$clinic, $branch], false);
            }
            $overview[] = $row;
        }

        return Inertia::render('dashboard', ['overview' => $overview, 'clinicName' => $clinic->name]);
    }
}
