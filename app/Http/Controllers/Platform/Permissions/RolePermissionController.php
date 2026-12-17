<?php

namespace App\Http\Controllers\Platform\Permissions;

use App\Http\Controllers\Controller;
use App\Models\Roles\Role;
use App\Services\RolePermissions\RolePermissionApprovalService;
use App\Services\RolePermissions\RolePermissionAssignmentService;
use App\Services\RolePermissions\RolePermissionChangeReviewService;
use App\Services\RolePermissions\RolePermissionOwnerAuthorizer;
use App\Services\RolePermissions\RolePermissionRequestService;
use App\Services\RolePermissions\RolePermissionWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class RolePermissionController extends Controller
{
    public function index(Request $request, RolePermissionOwnerAuthorizer $authorizer, RolePermissionChangeReviewService $review, RolePermissionWorkflow $workflow): Response
    {
        $owner = $authorizer->authorize();
        $filters = $request->validate([
            'role_id' => ['nullable', 'integer', 'min:1'],
            'change' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'assigned' => ['nullable', Rule::in(['yes', 'no'])],
            'sensitivity' => ['nullable', Rule::in(['low', 'medium', 'high', 'critical'])],
            'history_q' => ['nullable', 'string', 'max:100'],
            'history_status' => ['nullable', Rule::in(['expired', 'consumed'])],
        ]);
        $roles = Role::query()->where('scope', 'platform')->whereNull('clinic_id')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'code', 'is_system']);
        $role = isset($filters['role_id']) ? $roles->find((int) $filters['role_id']) : $roles->first();
        abort_if(isset($filters['role_id']) && $role === null, 404);
        $permissions = DB::table('permissions')->where('code', 'like', 'platform.%')
            ->leftJoin('role_permissions as assignment', function ($join) use ($role): void {
                $join->on('assignment.permission_id', '=', 'permissions.id')->where('assignment.role_id', '=', $role?->id);
            });
        if (isset($filters['q'])) {
            $pattern = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $permissions->whereRaw("LOWER(permissions.code) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }
        if (isset($filters['assigned'])) {
            $filters['assigned'] === 'yes' ? $permissions->whereNotNull('assignment.role_id') : $permissions->whereNull('assignment.role_id');
        }
        if (isset($filters['sensitivity'])) {
            $permissions->where('permissions.sensitivity', $filters['sensitivity']);
        }

        $requests = $audit = [];
        if ($role !== null) {
            $requests = $workflow->activeRequests()
                ->join('permissions', 'permissions.id', '=', 'role_permission_change_requests.permission_id')
                ->where('role_permission_change_requests.role_id', $role->id)->where('requested_by', $owner->id)
                ->where('permissions.code', 'like', 'platform.%')
                ->orderByDesc('role_permission_change_requests.id')->limit(50)->get([
                    'role_permission_change_requests.id', 'operation', 'status', 'expires_at', 'permissions.code',
                ]);
            $audit = DB::table('role_permission_change_audits as audit')
                ->join('permissions', 'permissions.id', '=', 'audit.permission_id')
                ->where('audit.role_id', $role->id)->where('permissions.code', 'like', 'platform.%')
                ->orderByDesc('audit.id')->limit(50)->get([
                    'audit.id', 'audit.change_request_id', 'audit.performed_by', 'audit.operation',
                    'audit.was_assigned', 'audit.is_assigned', 'audit.created_at', 'permissions.code',
                ]);
        }
        Inertia::encryptHistory();

        $now = now()->format('Y-m-d H:i:s');
        $history = $workflow->requests()
            ->join('permissions', 'permissions.id', '=', 'role_permission_change_requests.permission_id')
            ->where('role_permission_change_requests.role_id', $role?->id)
            ->where('requested_by', $owner->id)
            ->where('permissions.code', 'like', 'platform.%');
        $state = $filters['history_status'] ?? null;
        $history->where(function ($rows) use ($state, $now): void {
            if ($state !== 'expired') {
                $rows->where('status', 'consumed');
            }
            if ($state !== 'consumed') {
                $rows->orWhere(fn ($expired) => $expired->whereIn('status', ['pending', 'approved'])
                    ->whereNull('consumed_at')->where('expires_at', '<=', $now));
            }
        });
        if (isset($filters['history_q'])) {
            $pattern = '%'.strtr($filters['history_q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $history->whereRaw("LOWER(permissions.code) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }

        return Inertia::render('platform/security/role-permissions/index', [
            'roles' => $roles, 'role' => $role, 'filters' => $filters,
            'permissions' => $permissions->orderBy('permissions.code')->paginate(25, [
                'permissions.id', 'permissions.code', 'permissions.sensitivity', 'assignment.role_id as assignment_role',
            ])->appends($filters),
            'requests' => $requests, 'audit' => $audit,
            'history' => $history->orderByDesc('role_permission_change_requests.id')
                ->paginate(25, ['role_permission_change_requests.id', 'operation', 'status', 'expires_at', 'permissions.code'], 'history_page')
                ->appends($filters)
                ->through(fn ($row) => (array) $row + ['expired' => $row->status !== 'consumed']),
            'review' => isset($filters['change']) ? $review->review((int) $filters['change']) : null,
        ]);
    }

    public function store(Request $request, RolePermissionRequestService $service): RedirectResponse
    {
        $data = $request->validate([
            'role_id' => ['required', 'integer', 'min:1'],
            'permission_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', Rule::in(['assign', 'revoke'])],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        $role = (int) $data['role_id'];
        $permission = (int) $data['permission_id'];
        $id = $data['operation'] === 'assign'
            ? $service->requestAssignment($role, $permission, $data['reason'])
            : $service->requestRevocation($role, $permission, $data['reason']);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Permission change requested.')]);

        return to_route('platform.security.role-permissions.index', ['role_id' => $role, 'change' => $id], 303);
    }

    public function approve(Request $request, int $change, RolePermissionApprovalService $service): RedirectResponse
    {
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $data = Validator::make($body, ['password' => ['required', 'string', 'max:1024']])->validate();
        try {
            $service->approve($change, $data['password']);
        } catch (AuthorizationException $exception) {
            throw ValidationException::withMessages(['password' => $exception->getMessage()]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Permission change approved.')]);

        return back(status: 303);
    }

    public function execute(Request $request, int $change, RolePermissionAssignmentService $service): RedirectResponse
    {
        $data = $request->validate(['operation' => ['required', Rule::in(['assign', 'revoke'])]]);
        if ($data['operation'] === 'assign') {
            $service->executeApprovedAssignment($change);
        } else {
            $service->executeApprovedRevocation($change);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Permission change executed.')]);

        return back(status: 303);
    }
}
